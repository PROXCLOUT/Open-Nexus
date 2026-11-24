<?php

declare(strict_types=1);

namespace App\Hosting\Ssh;

use App\Api\ApiController;
use App\Api\Body;
use App\Audit\Audit;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\SshUser;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\AccessGate;
use App\Hosting\ConditionalReauth;
use App\Hosting\Files\FileGateway;
use App\Job\JobQueue;
use App\Security\Access;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** SSH/SFTP logins of an environment and the connection data of the gateway. Public keys only; a login with `shell: true` needs a fresh proof of the person. */
final class SshController extends ApiController
{
    private const USERNAME = '/^[a-z][a-z0-9_-]{2,31}$/';
    private const MAX_KEYS = 10;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly AccessGate $gate,
        private readonly SshGateway $gateway,
        private readonly FileGateway $files,
        private readonly ConditionalReauth $reauth,
        private readonly Events $events,
        private readonly JobQueue $jobs,
        private readonly Settings $settings,
        private readonly SshPassword $passwords,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/environments/{environmentId}/ssh', 'getEnvironmentSsh', 'ssh.read')]
    public function connection(string $environmentId): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'ssh');
        $s = $this->gateway->settings();
        $slug = SshGateway::slug($environment);

        return $this->json([
            'enabled' => $s['enabled'], 'host' => $this->gateway->host(), 'port' => $s['port'], 'usernamePattern' => '<user>@'.$slug, 'hostKeyFingerprints' => $this->gateway->hostKeys(),
            'allowedKeyTypes' => $s['allowedKeyTypes'], 'loginSuffix' => $slug, 'allowPasswordAuth' => $this->passwords->allowed(), 'passwordMinLength' => $this->passwords->minLength(),
            'ftp' => ['status' => ($s['ftps']['enabled'] ?? false) ? 'ftps' : 'off', 'host' => ($s['ftps']['enabled'] ?? false) ? $this->gateway->host() : null, 'port' => ($s['ftps']['enabled'] ?? false) ? ($s['ftps']['port'] ?? 990) : null],
            'exampleCommand' => sprintf('sftp -P %d <user>@%s@%s', $s['port'], $slug, $this->gateway->host()),
        ]);
    }

    #[Op('GET', '/environments/{environmentId}/ssh-users', 'listSshUsers', 'ssh.read')]
    public function list(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'ssh');
        $qb = $this->em->createQueryBuilder()->select('u')->from(SshUser::class, 'u')->where('u.environment = :e')->setParameter('e', $environment);

        return $this->json(Page::from($request)->query($qb, 'u', ['u.username'], ['username' => 'u.username', 'createdAt' => 'u.createdAt'], 'username', static fn (SshUser $u) => $u->toArray()));
    }

    #[Op('POST', '/environments/{environmentId}/ssh-users', 'createSshUser', 'ssh.manage')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'ssh');
        $b = Body::from($request);
        $shell = $b->optionalBool('shell') ?? false;
        $shell && $this->reauth->require($request, $user);
        $username = $b->string('username', 3, 32);
        preg_match(self::USERNAME, $username) === 1 || throw ProblemException::invalid('username', self::USERNAME);
        $this->em->getRepository(SshUser::class)->findOneBy(['environment' => $environment, 'username' => $username]) === null || throw ProblemException::conflict('ssh.user_exists');
        $max = (int) $this->settings->get('ssh.maxUsers', '20');
        $this->em->getRepository(SshUser::class)->count(['environment' => $environment]) >= $max && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxSshUsers', 'max' => $max]);
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $keys = $this->keys($b->optionalList('publicKeys', 0, self::MAX_KEYS) ?? []);
        $given = $this->givenPassword($b);
        $passwordAuth = ($b->optionalBool('passwordAuth') ?? false) || $given !== null;
        $keys !== [] || $passwordAuth || throw ProblemException::invalid('publicKeys', 'required (or passwordAuth)');
        $generated = null;
        if ($passwordAuth) {
            $this->passwords->assertAllowed();
            $given === null || $this->passwords->assertValid($given);
            $password = $given ?? $generated = $this->passwords->generate();
        }

        $this->gateway->ensure($environment->getProject()->getNode());
        $sshUser = new SshUser($environment, $username, $keys, $shell, $target instanceof Service ? $target->getId() : null);
        isset($password) && $sshUser->setPassword($this->passwords->hash($password));
        $this->push($sshUser, $target);
        $this->em->persist($sshUser);
        $this->em->flush();
        foreach ($keys as $key) {
            $this->keyEvent('ssh.key_added', $environment, $username, $key['fingerprint']);
        }
        // never the password or its hash: only that there is one
        $this->audit->record($user->getEmail(), 'ssh.user.created', $username, ['environmentId' => $environment->getId(), 'keys' => count($keys), 'passwordAuth' => isset($password), 'shell' => $shell, 'projectId' => $environment->projectId()], $environment->getSubscription());

        return $this->json($sshUser->toArray() + ['generatedPassword' => $generated], 201);
    }

    #[Op('POST', '/environments/{environmentId}/ssh-users/{sshUserId}/password', 'setSshUserPassword', 'ssh.manage')]
    public function setPassword(string $environmentId, string $sshUserId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sshUser = $this->find($environmentId, $sshUserId);
        $given = $this->givenPassword(Body::from($request));
        $this->passwords->assertAllowed();
        $given === null || $this->passwords->assertValid($given);
        $password = $given ?? $this->passwords->generate();

        $sshUser->setPassword($this->passwords->hash($password));
        $environment = $sshUser->getEnvironment();
        $this->push($sshUser, $this->files->target($environment, $sshUser->getServiceId()));
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ssh.password_set', $sshUser->getUsername(), ['environmentId' => $environment->getId(), 'method' => $given === null ? 'generated' : 'password', 'projectId' => $environment->projectId()], $environment->getSubscription());

        return $this->json(['generatedPassword' => $given === null ? $password : null, 'passwordSetAt' => $sshUser->toArray()['passwordSetAt']]);
    }

    /** The password as sent (no trimming: spaces are part of it) */
    private function givenPassword(Body $b): ?string
    {
        $value = $b->all()['password'] ?? null;
        $value === null || is_string($value) || throw ProblemException::invalid('password', 'string');

        return $value === '' ? throw ProblemException::invalid('password', 'min length '.$this->passwords->minLength()) : $value;
    }

    #[Op('GET', '/environments/{environmentId}/ssh-users/{sshUserId}', 'getSshUser', 'ssh.read')]
    public function show(string $environmentId, string $sshUserId): JsonResponse
    {
        return $this->json($this->find($environmentId, $sshUserId)->toArray());
    }

    #[Op('PATCH', '/environments/{environmentId}/ssh-users/{sshUserId}', 'updateSshUser', 'ssh.manage')]
    public function update(string $environmentId, string $sshUserId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sshUser = $this->find($environmentId, $sshUserId);
        $b = Body::from($request);
        $shell = $b->optionalBool('shell');
        $shell === true && !$sshUser->hasShell() && $this->reauth->require($request, $user);
        $keys = $b->has('publicKeys') ? $this->keys($b->optionalList('publicKeys', 1, self::MAX_KEYS) ?? throw ProblemException::invalid('publicKeys', 'required')) : null;
        $old = array_column($sshUser->getPublicKeys(), 'fingerprint');
        $keys !== null && ($keys = $this->keepAddedAt($keys, $sshUser->getPublicKeys()));

        $sshUser->change($keys, $shell, $b->optionalBool('enabled'));
        $environment = $sshUser->getEnvironment();
        $this->push($sshUser, $this->files->target($environment, $sshUser->getServiceId()));
        $this->em->flush();
        if ($keys !== null) {
            $new = array_column($keys, 'fingerprint');
            foreach (array_diff($new, $old) as $fp) {
                $this->keyEvent('ssh.key_added', $environment, $sshUser->getUsername(), $fp);
            }
            foreach (array_diff($old, $new) as $fp) {
                $this->keyEvent('ssh.key_removed', $environment, $sshUser->getUsername(), $fp);
            }
        }

        return $this->json($sshUser->toArray());
    }

    #[Op('DELETE', '/environments/{environmentId}/ssh-users/{sshUserId}', 'deleteSshUser', 'ssh.manage')]
    public function delete(string $environmentId, string $sshUserId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sshUser = $this->find($environmentId, $sshUserId);

        return $this->planOrJob(
            $request,
            new Plan('ssh.user.delete', [['plan.ssh_user_delete', ['username' => $sshUser->getUsername()]], 'plan.ssh_sessions_end'], true),
            fn () => $this->jobs->enqueue('ssh.user_delete', $user, $sshUser->getUsername(), ['sshUserId' => $sshUser->getId()], $sshUser->getEnvironment(), ['type' => 'sshuser', 'id' => $sshUser->getId()]),
        );
    }

    /** `ssh.user.set` takes the whole state of the login: keys, shell, enabled */
    private function push(SshUser $sshUser, Environment|Service $target): void
    {
        $environment = $sshUser->getEnvironment();
        $this->files->call($target, 'ssh.user.set', [
            'login' => $sshUser->getUsername().'@'.SshGateway::slug($environment), 'username' => $sshUser->getUsername(),
            'publicKeys' => array_map(static fn (array $k) => $k['publicKey'], $sshUser->getPublicKeys()),
            // only the hash, and only while the setting allows password logins
            'passwordHash' => $this->passwords->allowed() ? $sshUser->getPasswordHash() : null,
            'shell' => $sshUser->hasShell(), 'enabled' => $sshUser->isEnabled(),
        ]);
        $sshUser->setStatus('active');
    }

    /** @param list<mixed> $lines @return list<array<string, mixed>> */
    private function keys(array $lines): array
    {
        $allowed = $this->gateway->settings()['allowedKeyTypes'];
        $keys = [];
        foreach ($lines as $line) {
            $key = SshKeys::parse(is_array($line) ? (string) ($line['publicKey'] ?? '') : (is_string($line) ? $line : ''), $allowed);
            $keys[$key['fingerprint']] = $key;
        }

        return array_values($keys);
    }

    /** @param list<array<string, mixed>> $keys @param list<array<string, mixed>> $old */
    private function keepAddedAt(array $keys, array $old): array
    {
        $byPrint = array_column($old, null, 'fingerprint');

        return array_map(static fn (array $k) => isset($byPrint[$k['fingerprint']]) ? ['addedAt' => $byPrint[$k['fingerprint']]['addedAt']] + $k : $k, $keys);
    }

    private function keyEvent(string $key, Environment $environment, string $username, string $fingerprint): void
    {
        $this->events->publish($key, ['environment' => $environment->getName(), 'username' => $username, 'fingerprint' => $fingerprint], ['customerId' => $environment->customerId(), 'subscriptionId' => (string) $environment->subscriptionId(), 'projectId' => $environment->projectId(), 'environmentId' => $environment->getId()]);
    }

    private function find(string $environmentId, string $id): SshUser
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'ssh');
        $sshUser = $this->em->find(SshUser::class, $id);

        return $sshUser !== null && $sshUser->getEnvironment()->getId() === $environment->getId() ? $sshUser : throw ProblemException::notFound('sshuser.not_found');
    }
}
