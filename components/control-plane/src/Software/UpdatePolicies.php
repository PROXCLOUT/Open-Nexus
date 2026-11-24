<?php

declare(strict_types=1);

namespace App\Software;

use App\Api\ProblemException;
use App\Entity\Project;
use App\Entity\Subscription;
use App\System\Settings;
use App\System\Settings\SettingsEngine;

/**
 * Update policies of subscriptions and projects (contracts/software-and-bulk.md section 1, rule 1 and 5): how much may be updated automatically, pins, trial
 * in staging, announcement time. The effective level is the strictest of the server ceiling (`updates.customerAutoMax`), the subscription and the project.
 */
final readonly class UpdatePolicies
{
    public const LEVELS = ['off' => 0, 'security_only' => 1, 'minor' => 2];
    private const DEFAULT = ['auto' => null, 'pins' => [], 'trialInStagingFirst' => false, 'notifyDaysBefore' => 3];

    public function __construct(private Settings $settings, private SettingsEngine $engine)
    {
    }

    /** What the operator allows customers to switch on at most */
    public function ceiling(): string
    {
        $value = $this->engine->value('updates', 'customerAutoMax');

        return is_string($value) && isset(self::LEVELS[$value]) ? $value : 'security_only';
    }

    /** The level for subscriptions that did not choose: the operator default, never above the ceiling */
    public function serverDefault(): string
    {
        $value = $this->engine->value('updates', 'defaultCustomerPolicy.auto');

        return self::strictest($this->ceiling(), is_string($value) && isset(self::LEVELS[$value]) ? $value : $this->ceiling());
    }

    /** @return array{auto: string|null, pins: list<array{componentId: string, version: string}>, trialInStagingFirst: bool, notifyDaysBefore: int} */
    public function stored(string $scope, string $id): array
    {
        try {
            $raw = $this->settings->getJson($this->key($scope, $id)) ?? [];
        } catch (\JsonException) {
            $raw = [];
        }

        return array_replace(self::DEFAULT, array_intersect_key($raw, self::DEFAULT));
    }

    /**
     * @param array<string, mixed> $input `SoftwareUpdatePolicy`
     *
     * @return array<string, mixed> the stored policy
     *
     * @throws ProblemException 422 validation.failed|software.policy_exceeds_ceiling
     */
    public function save(Subscription|Project $target, array $input, bool $persist = true): array
    {
        $unknown = array_diff(array_keys($input), array_keys(self::DEFAULT));
        $unknown === [] || throw ProblemException::invalid((string) reset($unknown), 'unknown field');
        $policy = $this->stored($target instanceof Project ? 'project' : 'subscription', $target->getId());

        if (array_key_exists('auto', $input)) {
            $auto = $input['auto'];
            $auto === null || is_string($auto) && isset(self::LEVELS[$auto]) || throw ProblemException::invalid('auto', 'null, off, security_only or minor');
            if ($auto !== null) {
                $limit = $target instanceof Project ? $this->effectiveLevel($target->getSubscription(), null)['auto'] : $this->ceiling();
                self::LEVELS[$auto] > self::LEVELS[$limit] && throw new ProblemException(422, 'software.policy_exceeds_ceiling', ['max' => $limit]);
            }
            $policy['auto'] = $auto;
        }
        if (array_key_exists('pins', $input)) {
            is_array($input['pins']) && array_is_list($input['pins']) && count($input['pins']) <= 100 || throw ProblemException::invalid('pins', 'list up to 100');
            $pins = [];
            foreach ($input['pins'] as $pin) {
                is_array($pin) && is_string($pin['componentId'] ?? null) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $pin['componentId']) === 1
                    && is_string($pin['version'] ?? null) && preg_match('/^[0-9A-Za-z.*_+~-]{1,40}$/', $pin['version']) === 1 || throw ProblemException::invalid('pins', 'componentId and version');
                $pins[] = ['componentId' => $pin['componentId'], 'version' => $pin['version']];
            }
            $policy['pins'] = $pins;
        }
        if (array_key_exists('trialInStagingFirst', $input)) {
            is_bool($input['trialInStagingFirst']) || throw ProblemException::invalid('trialInStagingFirst', 'boolean');
            $policy['trialInStagingFirst'] = $input['trialInStagingFirst'];
        }
        if (array_key_exists('notifyDaysBefore', $input)) {
            is_int($input['notifyDaysBefore']) && $input['notifyDaysBefore'] >= 1 && $input['notifyDaysBefore'] <= 30 || throw ProblemException::invalid('notifyDaysBefore', 'integer 1-30');
            $policy['notifyDaysBefore'] = $input['notifyDaysBefore'];
        }
        $persist && $this->settings->setJson($this->key($target instanceof Project ? 'project' : 'subscription', $target->getId()), $policy);

        return $policy;
    }

    /**
     * @return array{auto: string, inheritedFrom: string, pins: list<array{componentId: string, version: string, from: string}>, notifyDaysBefore: int, trialInStagingFirst: bool}
     */
    public function effectiveLevel(Subscription $subscription, ?Project $project): array
    {
        $sub = $this->stored('subscription', $subscription->getId());
        $level = $this->serverDefault();
        $from = 'server';
        if ($sub['auto'] !== null && self::LEVELS[$sub['auto']] <= self::LEVELS[$level]) {
            $level = $sub['auto'];
            $from = 'subscription';
        }
        $pins = array_map(static fn (array $p) => $p + ['from' => 'subscription'], $sub['pins']);
        $notify = $sub['notifyDaysBefore'];
        $trial = $sub['trialInStagingFirst'];
        if ($project !== null) {
            $own = $this->stored('project', $project->getId());
            if ($own['auto'] !== null && self::LEVELS[$own['auto']] <= self::LEVELS[$level]) {
                $level = $own['auto'];
                $from = 'project';
            }
            array_push($pins, ...array_map(static fn (array $p) => $p + ['from' => 'project'], $own['pins']));
            $notify = max($notify, $own['notifyDaysBefore']);
            $trial = $trial || $own['trialInStagingFirst'];
        }

        return ['auto' => $level, 'inheritedFrom' => $from, 'pins' => $pins, 'notifyDaysBefore' => $notify, 'trialInStagingFirst' => $trial];
    }

    /** @return array<string, mixed> `SoftwareUpdatePolicyView` */
    public function view(Subscription|Project $target): array
    {
        $own = $this->stored($target instanceof Project ? 'project' : 'subscription', $target->getId());
        $effective = $target instanceof Project ? $this->effectiveLevel($target->getSubscription(), $target) : $this->effectiveLevel($target, null);

        return [
            'policy' => ['auto' => $own['auto'], 'pins' => $own['pins'], 'trialInStagingFirst' => $own['trialInStagingFirst'], 'notifyDaysBefore' => $own['notifyDaysBefore']],
            'effective' => ['auto' => $effective['auto'], 'inheritedFrom' => $effective['inheritedFrom'], 'pins' => $effective['pins']],
            'ceiling' => $this->ceiling(),
        ];
    }

    /** Whether a pin holds this component at its installed version (`8.2.*` patterns) */
    public static function pinned(array $pins, string $componentId, string $version): bool
    {
        foreach ($pins as $pin) {
            if ($pin['componentId'] === $componentId && fnmatch($pin['version'], $version)) {
                return true;
            }
        }

        return false;
    }

    public static function strictest(string $a, string $b): string
    {
        return self::LEVELS[$a] <= self::LEVELS[$b] ? $a : $b;
    }

    private function key(string $scope, string $id): string
    {
        return 'software.policy.'.$scope.'.'.$id;
    }
}
