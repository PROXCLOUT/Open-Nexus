<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\WordpressInstall;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Project\Environments;
use App\Security\Access;
use App\Security\Secrets;
use App\Service\ServiceCreator;
use App\Service\ServiceSpec;
use App\Store\StoreCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * WordPress toolkit (ADR-0016): sites of an environment, updates with snapshot and rollback, plugin switch, maintenance mode, one-time administrator
 * password, search and replace, hardening and the installation from the store template. WP-CLI runs in nexusd, inside the cell, as the project user,
 * with fixed argument vectors; this class only decides, plans and starts jobs.
 */
final class WordpressController extends ApiController
{
    private const SEARCH = '/^[A-Za-z0-9._~:\/?#@!$&()*+,;=%-]{1,255}$/';
    private const REPLACE = '/^[A-Za-z0-9._~:\/?#@!$&()*+,;=%-]{0,255}$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly WordpressInstalls $installs,
        private readonly WordpressUpdates $updates,
        private readonly WordpressStaging $staging,
        private readonly Cells $cells,
        private readonly ServiceCreator $creator,
        private readonly StoreCatalog $store,
        private readonly Secrets $secrets,
        private readonly JobQueue $jobs,
        private readonly ClockInterface $clock,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/environments/{environmentId}/wordpress', 'listWordpressInstalls', 'wordpress.read')]
    public function list(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $simple = $this->simple($user, $environment);
        $qb = $this->em->createQueryBuilder()->select('i')->from(WordpressInstall::class, 'i')->where('i.environment = :e')->setParameter('e', $environment);

        return $this->json(Page::from($request)->query($qb, 'i', ['i.path', 'i.siteUrl'], ['path' => 'i.path', 'version' => 'i.version'], 'path', fn (WordpressInstall $i) => $this->installs->view($i, $simple)));
    }

    #[Op('GET', '/environments/{environmentId}/wordpress/{installId}', 'getWordpressInstall', 'wordpress.read')]
    public function show(string $environmentId, string $installId, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);

        return $this->json($this->installs->view($install, $this->simple($user, $install->getEnvironment())));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/scan', 'scanWordpress', 'wordpress.read')]
    public function scan(string $environmentId, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $last = $this->installs->lastScan($environment);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < WordpressInstalls::SCAN_INTERVAL) {
            throw new ProblemException(429, 'wordpress.scan_rate_limited', ['retryAfter' => WordpressInstalls::SCAN_INTERVAL - ($now->getTimestamp() - $last->getTimestamp())]);
        }

        return $this->accepted($this->jobs->enqueue('wordpress.scan', $user, $environment->cellId(), ['environmentId' => $environment->getId()], $environment, ['type' => 'environment', 'id' => $environment->getId()]));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress', 'installWordpress', 'wordpress.manage')]
    public function install(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $body = Body::from($request);
        $title = $body->string('siteTitle', 1, 120);
        $email = $body->email('adminEmail');
        $adminUser = $body->optionalString('adminUser', 3, 60);
        $adminUser !== null && preg_match('/^[A-Za-z0-9._-]{3,60}$/', $adminUser) !== 1 && throw ProblemException::invalid('adminUser', '^[A-Za-z0-9._-]{3,60}$');
        $adminUser !== null && strtolower($adminUser) === 'admin' && throw new ProblemException(422, 'wordpress.admin_name_forbidden');
        $locale = $body->optionalString('locale', 2, 10) ?? 'de_DE';
        preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale) === 1 || throw ProblemException::invalid('locale', '^[a-z]{2,3}(_[A-Z]{2})?$');
        $hardening = $body->optionalString('hardening', 1, 20) ?? 'recommended';
        in_array($hardening, ['none', 'recommended'], true) || throw ProblemException::invalid('hardening', 'none or recommended');

        $plan = new Plan('wordpress.install', array_values(array_filter([['plan.wordpress_install', ['site' => $title]], $hardening === 'recommended' ? 'plan.wordpress_hardening' : null])));
        if (!$body->confirmed()) {
            return $this->json($plan->toArray());
        }
        $password = bin2hex(random_bytes(12));
        $name = $this->serviceName($environment);
        $parsed = ServiceSpec::parse(Body::of([
            'kind' => 'catalog',
            'catalog' => ['catalogId' => 'wordpress', 'inputs' => ['adminEmail' => $email, 'adminPassword' => $password, 'siteTitle' => $title]],
        ]), $name, $this->store->template(...));
        $job = $this->creator->create($environment, $name, $parsed, $user);
        $service = $this->em->getRepository(Service::class)->findOneBy(['environment' => $environment, 'name' => $name]);
        if ($service !== null) {
            $install = new WordpressInstall($environment, $service->getId(), '/var/www/html', true);
            $install->setPendingHardening($hardening === 'recommended');
            $this->em->persist($install);
        }
        // the administrator password is shown once, in the result of the job, to the person who asked
        $job->setSecrets($this->secrets->encrypt(json_encode(['adminUser' => $adminUser ?? 'wpadmin', 'adminPassword' => $password], JSON_THROW_ON_ERROR)));
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'wordpress.install', $environment->cellId(), ['environmentId' => $environment->getId(), 'hardening' => $hardening, 'locale' => $locale], $environment->getSubscription());

        return $this->accepted($job);
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/updates', 'updateWordpress', 'wordpress.manage')]
    public function update(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $body = Body::from($request);
        $resolved = $this->updates->resolve($install, $body->all());
        $trial = $body->optionalBool('trialInStaging') === true;
        $replace = $trial ? $this->staging->check($install, $body->optionalBool('overwrite') === true) : null;
        $resolved['breaking'] && $body->optionalBool('acknowledgeBreaking') !== true && throw new ProblemException(422, 'wordpress.breaking_not_acknowledged');

        $steps = $trial ? $this->cloneSteps($install, $replace) : [];
        $steps[] = 'plan.backup_before';
        foreach ($resolved['items'] as $item) {
            $steps[] = ['plan.wordpress_update_item', ['component' => $item['type'] === 'core' ? 'WordPress' : $item['slug'], 'from' => $item['from'], 'to' => $item['to']]];
        }
        $resolved['breaking'] && $steps[] = 'plan.software_breaking';
        $steps[] = $trial ? 'plan.wordpress_trial_only_staging' : 'plan.downtime_short';

        return $this->planOrJob($request, new Plan('wordpress.update', $steps), fn () => $trial
            ? $this->staging->start($install, $user, $replace, ['thenUpdate' => $resolved['payload']])
            : $this->updates->enqueue($install, $user, $resolved['payload']));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/clone-to-staging', 'cloneWordpressToStaging', 'wordpress.manage')]
    public function cloneToStaging(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $body = Body::from($request);
        $replace = $this->staging->check($install, $body->optionalBool('overwrite') === true);
        $options = ['discourageIndexing' => $body->optionalBool('discourageIndexing') ?? true, 'disableMail' => $body->optionalBool('disableMail') ?? true];

        return $this->planOrJob($request, new Plan('wordpress.clone', $this->cloneSteps($install, $replace), $replace !== null), function () use ($install, $user, $replace, $options) {
            $this->audit->record($user->getEmail(), 'wordpress.clone_staging', $install->getEnvironment()->cellId(), ['installId' => $install->getId(), 'replace' => $replace?->getId()], $install->getEnvironment()->getSubscription());

            return $this->staging->start($install, $user, $replace, $options);
        });
    }

    /** @return list<array{0: string, 1?: array<string, scalar>}|string> */
    private function cloneSteps(WordpressInstall $install, ?Environment $replace): array
    {
        $steps = [['plan.wordpress_clone', ['from' => $install->getEnvironment()->getName(), 'to' => $replace?->getName() ?? 'staging']], 'plan.secrets_not_copied'];
        $replace !== null && $steps[] = ['plan.wordpress_overwrite_staging', ['name' => $replace->getName()]];

        return $steps;
    }

    #[Op('PATCH', '/environments/{environmentId}/wordpress/{installId}/plugins/{pluginSlug}', 'updateWordpressPlugin', 'wordpress.manage')]
    public function plugin(string $environmentId, string $installId, string $pluginSlug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $active = Body::from($request)->optionalBool('active') ?? throw ProblemException::invalid('active', 'boolean');
        $known = array_column((array) ($install->getData()['plugins'] ?? []), 'slug');
        in_array($pluginSlug, $known, true) || throw ProblemException::notFound('wordpress.not_found');

        return $this->accepted($this->updates->enqueue($install, $user, ['mode' => 'plugin_state', 'slug' => $pluginSlug, 'active' => $active]));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/maintenance', 'setWordpressMaintenance', 'wordpress.manage')]
    public function maintenance(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $body = Body::from($request);
        $enabled = $body->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'boolean');
        $max = $body->optionalInt('maxMinutes', 5, 1440) ?? 120;

        return $this->accepted($this->updates->enqueueType('wordpress.maintenance', $install, $user, ['enabled' => $enabled, 'maxMinutes' => $max]));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/reset-admin-password', 'resetWordpressAdminPassword', 'wordpress.manage')]
    public function resetPassword(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $login = Body::from($request)->optionalString('userLogin', 1, 60);
        $login !== null && (preg_match('/^[A-Za-z0-9 ._@-]{1,60}$/', $login) !== 1 || str_starts_with($login, '-')) && throw ProblemException::invalid('userLogin', '^[A-Za-z0-9 ._@-]{1,60}$');
        $this->audit->record($user->getEmail(), 'wordpress.password_reset', $install->getEnvironment()->cellId(), ['installId' => $install->getId(), 'userLogin' => $login ?? 'first administrator'], $install->getEnvironment()->getSubscription());

        return $this->accepted($this->updates->enqueueType('wordpress.reset_password', $install, $user, ['userLogin' => $login]));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/search-replace', 'searchReplaceWordpress', 'wordpress.manage')]
    public function searchReplace(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $body = Body::from($request);
        $search = $body->string('search', 1, 255);
        $replace = $body->optionalString('replace', 0, 255) ?? '';
        $tables = $body->optionalString('tables', 1, 10) ?? 'prefix';
        in_array($tables, ['prefix', 'all'], true) || throw ProblemException::invalid('tables', 'prefix or all');
        if (preg_match(self::SEARCH, $search) !== 1 || preg_match(self::REPLACE, $replace) !== 1 || str_starts_with($search, '-') || str_starts_with($replace, '-') || $search === $replace) {
            throw new ProblemException(422, 'wordpress.search_replace_invalid');
        }
        if (!$body->confirmed()) {
            $matches = $this->dryRun($install, $search, $replace, $tables);

            return $this->json((new Plan('wordpress.search_replace', ['plan.backup_before', ['plan.wordpress_search_replace', ['tables' => $tables, 'matches' => $matches]]], true))->toArray());
        }
        $this->audit->record($user->getEmail(), 'wordpress.search_replace', $install->getEnvironment()->cellId(), ['installId' => $install->getId(), 'searchLength' => strlen($search), 'replaceLength' => strlen($replace)], $install->getEnvironment()->getSubscription());

        // the strings travel under `values`: the audit trail keeps their length, never the text
        return $this->accepted($this->updates->enqueueType('wordpress.search_replace', $install, $user, ['values' => ['search' => $search, 'replace' => $replace], 'tables' => $tables, 'searchLength' => strlen($search), 'replaceLength' => strlen($replace)]));
    }

    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/hardening', 'applyWordpressHardening', 'wordpress.manage')]
    public function hardening(string $environmentId, string $installId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $install = $this->find($environmentId, $installId);
        Environments::assertUsable($install->getEnvironment());
        $body = Body::from($request);
        $asked = $body->optionalList('checks', 0, 10) ?? [];
        foreach ($asked as $id) {
            is_string($id) && in_array($id, WordpressInstalls::FIXABLE, true) || throw ProblemException::invalid('checks', implode(', ', WordpressInstalls::FIXABLE));
        }
        $failing = [];
        foreach ((array) ($install->getData()['hardening'] ?? []) as $h) {
            in_array($h['id'], WordpressInstalls::FIXABLE, true) && $h['status'] !== 'ok' && ($asked === [] || in_array($h['id'], $asked, true)) && $failing[] = (string) $h['id'];
        }
        $failing !== [] || throw new ProblemException(422, 'wordpress.nothing_to_do');
        $steps = array_map(static fn (string $id) => ['plan.wordpress_hardening_item', ['check' => $id, 'undo' => 'wordpress.hardening.'.$id.'.undo']], $failing);

        return $this->planOrJob($request, new Plan('wordpress.hardening', $steps), fn () => $this->updates->enqueueType('wordpress.hardening', $install, $user, ['checks' => $failing]));
    }

    /** Counts what a replacement would change (`--dry-run`): nothing is written */
    private function dryRun(WordpressInstall $install, string $search, string $replace, string $tables): int
    {
        $service = $this->em->find(Service::class, $install->getServiceId()) ?? throw ProblemException::notFound('service.not_found');
        try {
            $r = $this->cells->call($service, 'wp.search_replace', ['path' => $install->getPath(), 'search' => $search, 'replace' => $replace, 'tables' => $tables, 'dryRun' => true]);
        } catch (NexusdException $e) {
            throw ProblemException::conflict('wordpress.not_detected', ['code' => $e->errorCode]);
        }

        return (int) ($r['matches'] ?? 0);
    }

    private function find(string $environmentId, string $installId): WordpressInstall
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $install = $this->em->find(WordpressInstall::class, $installId);

        return $install !== null && $install->getEnvironment()->getId() === $environment->getId() ? $install : throw ProblemException::notFound('wordpress.not_found');
    }

    /** Customers who cannot manage the site get the plain wording */
    private function simple(User $user, Environment $environment): bool
    {
        return !$user->grants()->operator && !$user->grants()->has('wordpress.manage', $environment);
    }

    private function serviceName(Environment $environment): string
    {
        $taken = array_map(static fn (Service $s) => $s->getName(), $this->em->getRepository(Service::class)->findBy(['environment' => $environment]));
        for ($i = 1; $i < 100; ++$i) {
            $name = $i === 1 ? 'wordpress' : 'wordpress-'.$i;
            if (!in_array($name, $taken, true)) {
                return $name;
            }
        }

        throw ProblemException::conflict('service.exists');
    }
}
