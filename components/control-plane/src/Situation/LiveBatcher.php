<?php

declare(strict_types=1);

namespace App\Situation;

/**
 * Backpressure of the live stream, one instance per connection: the same rule from the same origin on the same target within 5 seconds becomes one
 * `summary` event with a count, and a connection never gets more than `maxPerSecond` single events per second (the rest is folded into a `summary` too).
 * Nothing is queued without bound: what does not fit is counted, not kept.
 */
final class LiveBatcher
{
    public const WINDOW = 5;
    private const SEVERITY = ['info' => 0, 'warning' => 1, 'critical' => 2];

    /** @var array<string, int> key => time of the last event that went out */
    private array $last = [];
    /** @var array<int, int> second => events sent in it */
    private array $perSecond = [];

    public function __construct(private readonly int $maxPerSecond, private readonly bool $operator)
    {
    }

    public static function atLeast(string $severity, string $minimum): bool
    {
        return (self::SEVERITY[$severity] ?? 0) >= (self::SEVERITY[$minimum] ?? 0);
    }

    /**
     * @param list<Signal> $signals oldest first
     *
     * @return list<array{id: string, event: string, data: array<string, mixed>}> in the order to send
     */
    public function batch(array $signals): array
    {
        $out = [];
        $folded = [];
        foreach ($signals as $s) {
            $key = $s->kind.'|'.$s->action.'|'.$s->ruleId.'|'.$s->originId().'|'.$s->targetKey();
            $second = $s->ts;
            $recent = isset($this->last[$key]) && $s->ts - $this->last[$key] < self::WINDOW;
            if ($recent || ($this->perSecond[$second] ?? 0) >= $this->maxPerSecond) {
                $f = &$folded[$key];
                $f ??= ['count' => 0, 'signal' => $s, 'severity' => $s->severity];
                ++$f['count'];
                $f['id'] = $s->id;
                self::atLeast($s->severity, $f['severity']) && $f['severity'] = $s->severity;
                unset($f);
                continue;
            }
            $this->last[$key] = $s->ts;
            $this->perSecond[$second] = ($this->perSecond[$second] ?? 0) + 1;
            $event = LiveEvents::of($s, $this->operator);
            $out[] = ['id' => $s->id, 'event' => $event['type'], 'data' => $event];
        }
        foreach ($folded as $f) {
            $event = LiveEvents::of($f['signal'], $this->operator);
            $event['type'] = 'summary';
            $event['severity'] = $f['severity'];
            $event['count'] = $f['count'];
            $event['messageKey'] = 'security.live.summary';
            $event['params'] = ['count' => $f['count'], 'minutes' => 1];
            $out[] = ['id' => $f['id'], 'event' => 'summary', 'data' => $event];
        }
        usort($out, static fn (array $a, array $b) => strcmp($a['id'], $b['id']));
        // forget what is old, so the state stays small on a long connection
        $horizon = (int) (array_key_last($this->perSecond) ?? 0) - 60;
        $this->perSecond = array_filter($this->perSecond, static fn (int $k) => $k >= $horizon, ARRAY_FILTER_USE_KEY);
        $this->last = array_filter($this->last, static fn (int $t) => $t >= $horizon);

        return $out;
    }
}
