<?php

declare(strict_types=1);

namespace App\Nexusd;

/**
 * Answers of a worker are foreign input (ADR-0029, T6): a compromised worker must not be able to attack the control plane through its answers. Everything
 * is bounded and shaped here before the rest of the code sees a value: size limit, strict JSON object, `ok` is a boolean, a result is an object, an
 * error code has the form of a stable code, no field is trusted for identity (the node of an answer is the node of the connection, never a value in the body).
 */
final class WorkerResponses
{
    /** Bytes of an answer (the relay passes at most 8 MiB of a request, answers of operations are far smaller; downloads use streams) */
    public const MAX_BYTES = 8 << 20;
    public const MAX_EVENTS = 1000;
    private const MAX_DEPTH = 32;

    /**
     * @return array<string, mixed> the decoded answer: `ok: true` with `result` (array), or `ok: false` with `error: {code, message}`
     *
     * @throws NexusdException nexusd.unavailable (message `invalid_response`) for anything that does not fit
     */
    public static function decode(string $content): array
    {
        if ($content === '' || strlen($content) > self::MAX_BYTES) {
            throw self::invalid();
        }
        try {
            $data = json_decode($content, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::invalid();
        }
        if (!is_array($data) || array_is_list($data) && $data !== [] || !is_bool($data['ok'] ?? null)) {
            throw self::invalid();
        }
        if ($data['ok']) {
            $result = $data['result'] ?? [];
            if (!is_array($result) || isset($data['error'])) {
                throw self::invalid();
            }
            $data['result'] = $result;

            return $data;
        }
        $error = $data['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;
        if (!is_string($code) || preg_match('/^[a-z0-9_]{1,32}(\.[a-z0-9_]{1,40}){1,3}$/', $code) !== 1) {
            throw self::invalid();
        }
        $message = $error['message'] ?? '';
        $data['error'] = ['code' => $code, 'message' => is_string($message) ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', ' ', $message) ?? '', 0, 300) : ''];

        return $data;
    }

    /**
     * The event batch of `GET /v1/events`: a bounded list of objects with an integer `seq`; the hash chain itself is checked by the audit ingest.
     *
     * @param array<string, mixed> $data an answer that passed `decode`
     *
     * @return array{events: list<array<string, mixed>>, lastSeq: int, headHash: string}
     */
    public static function events(array $data, int $limit): array
    {
        $events = $data['events'] ?? [];
        if (!is_array($events) || !array_is_list($events) || count($events) > min(self::MAX_EVENTS, max(1, $limit))) {
            throw self::invalid();
        }
        foreach ($events as $event) {
            if (!is_array($event) || !is_int($event['seq'] ?? null) || $event['seq'] < 1 || !is_string($event['hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $event['hash']) !== 1) {
                throw self::invalid();
            }
        }
        $last = $data['lastSeq'] ?? 0;
        $head = $data['headHash'] ?? '';
        if (!is_int($last) || $last < 0 || !is_string($head) || strlen($head) > 64) {
            throw self::invalid();
        }

        return ['events' => $events, 'lastSeq' => $last, 'headHash' => $head];
    }

    private static function invalid(): NexusdException
    {
        return new NexusdException('nexusd.unavailable', 0, 'invalid_response');
    }
}
