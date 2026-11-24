<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\WordpressInstall;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What an update of a WordPress site consists of (core, plugins, themes), shared by `POST /wordpress/{id}/updates`, the update centre
 * (`app_package`) and the automatic updates: all of them start the same job `wordpress.update` (no second path past the checks).
 */
final readonly class WordpressUpdates
{
    private const SLUG = '/^[a-z0-9][a-z0-9_-]{0,99}$/';

    public function __construct(private EntityManagerInterface $em, private JobQueue $jobs)
    {
    }

    /**
     * @param array<string, mixed> $request `WordpressUpdateRequest`
     *
     * @return array{items: list<array{type: string, slug: string, from: string, to: string, level: string}>, breaking: bool, payload: array<string, mixed>}
     *
     * @throws ProblemException 422 validation.failed|wordpress.nothing_to_do
     */
    public function resolve(WordpressInstall $install, array $request): array
    {
        $plugins = (array) ($request['plugins'] ?? []);
        $themes = (array) ($request['themes'] ?? []);
        $core = ($request['core'] ?? false) === true;
        $core || $plugins !== [] || $themes !== [] || throw ProblemException::invalid('core', 'at least one of core, plugins, themes');
        foreach ([...$plugins, ...$themes] as $slug) {
            is_string($slug) && ($slug === '*' || preg_match(self::SLUG, $slug) === 1) || throw ProblemException::invalid('plugins', 'slug or *');
        }
        count($plugins) <= 200 && count($themes) <= 50 || throw ProblemException::invalid('plugins', 'too many');

        $data = $install->getData();
        $items = [];
        if ($core && $install->getUpdateVersion() !== null) {
            $items[] = ['type' => 'core', 'slug' => 'core', 'from' => $install->getVersion(), 'to' => $install->getUpdateVersion(), 'level' => WordpressInstalls::level($install->getVersion(), $install->getUpdateVersion())];
        }
        foreach (['plugin' => [$plugins, (array) ($data['plugins'] ?? [])], 'theme' => [$themes, (array) ($data['themes'] ?? [])]] as $type => [$wanted, $have]) {
            $bySlug = array_column($have, null, 'slug');
            foreach ($wanted as $slug) {
                $slug === '*' || isset($bySlug[$slug]) || throw ProblemException::invalid($type === 'plugin' ? 'plugins' : 'themes', 'installed '.$type);
            }
            foreach ($have as $c) {
                if (($c['updateVersion'] ?? null) !== null && (in_array('*', $wanted, true) || in_array($c['slug'], $wanted, true))) {
                    $items[] = ['type' => $type, 'slug' => (string) $c['slug'], 'from' => (string) $c['version'], 'to' => (string) $c['updateVersion'], 'level' => WordpressInstalls::componentLevel((string) $c['version'], (string) $c['updateVersion'])];
                }
            }
        }
        $items !== [] || throw new ProblemException(422, 'wordpress.nothing_to_do');
        $breaking = array_filter($items, static fn (array $i) => $i['level'] === 'major') !== [];

        return [
            'items' => $items, 'breaking' => $breaking,
            'payload' => [
                'installId' => $install->getId(), 'core' => array_filter($items, static fn (array $i) => $i['type'] === 'core') !== [],
                'plugins' => array_values(array_map(static fn (array $i) => $i['slug'], array_filter($items, static fn (array $i) => $i['type'] === 'plugin'))),
                'themes' => array_values(array_map(static fn (array $i) => $i['slug'], array_filter($items, static fn (array $i) => $i['type'] === 'theme'))),
                'versions' => array_column($items, 'to', 'slug'),
            ],
        ];
    }

    /** @param array<string, mixed> $payload `resolve()['payload']` or {mode: plugin_state, slug, active} */
    public function enqueue(WordpressInstall $install, User|string $actor, array $payload): Job
    {
        return $this->enqueueType('wordpress.update', $install, $actor, $payload);
    }

    /** @param array<string, mixed> $payload */
    public function enqueueType(string $type, WordpressInstall $install, User|string $actor, array $payload = []): Job
    {
        $service = $this->em->find(Service::class, $install->getServiceId());
        $target = $install->getEnvironment()->cellId().'/'.($service?->getWorkload() ?? $install->getServiceId());

        return $this->jobs->enqueue($type, $actor, $target, ['installId' => $install->getId()] + $payload, $install, ['type' => 'wordpress', 'id' => $install->getId()]);
    }
}
