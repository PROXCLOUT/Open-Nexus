<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\ProblemException;
use App\Entity\Stack;
use App\Service\GitUrl;

/** Repository and ref of a stack (ADR-0030 2.2 and 2.3): what the operator types becomes the canonical form the server's approval line uses. */
final class StackRefs
{
    /** @throws ProblemException 422 stack.repo_invalid */
    public static function repo(string $input): string
    {
        $input = trim($input);
        try {
            $url = GitUrl::normalize($input, true);
        } catch (\InvalidArgumentException) {
            throw new ProblemException(422, 'stack.repo_invalid', ['field' => 'repo']);
        }
        if (preg_match('#^ssh://git@github\.com/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.git$#', $url) !== 1) {
            throw new ProblemException(422, 'stack.repo_invalid', ['field' => 'repo']);
        }

        return $url;
    }

    /**
     * The ref rule the server approves: `refs/heads/<branch>`, `refs/tags/<pattern>` (`*` inside one path part) or a 40-hex commit.
     * A bare name is a branch.
     *
     * @throws ProblemException 422 stack.ref_invalid
     */
    public static function rule(string $input): string
    {
        $input = trim($input);
        if (preg_match('/^[0-9a-f]{40}$/', $input) === 1) {
            return $input;
        }
        $rule = str_starts_with($input, 'refs/') ? $input : 'refs/heads/'.$input;
        $name = preg_replace('#^refs/(heads|tags)/#', '', $rule, -1, $found);
        if ($found !== 1 || $name === '' || strlen($rule) > 255 || str_contains($name, '..') || str_contains($name, '//') || str_ends_with($name, '/') || str_ends_with($name, '.lock')
            || str_starts_with($name, '-') || str_starts_with($name, '/') || preg_match('#^[A-Za-z0-9._/*+@-]+$#', $name) !== 1
            || (str_starts_with($rule, 'refs/heads/') && str_contains($name, '*'))) {
            throw new ProblemException(422, 'stack.ref_invalid', ['field' => 'ref']);
        }

        return $rule;
    }

    /** A rule that needs a concrete tag to look at (`refs/tags/v*`) */
    public static function isPattern(string $rule): bool
    {
        return str_contains($rule, '*');
    }

    /** Does a concrete ref (a tag name, a branch name or a commit) belong to the rule? */
    public static function matches(string $rule, string $concrete): bool
    {
        if (!self::isPattern($rule)) {
            return $rule === $concrete;
        }
        $regex = '#^'.str_replace('\*', '[^/]*', preg_quote($rule, '#')).'$#';

        return preg_match($regex, $concrete) === 1;
    }

    /** The ref to hand to `stack.inspect`: a concrete one (a rule with `*` needs the operator to name a tag) */
    public static function concrete(string $rule, ?string $requested): string
    {
        if ($requested !== null && $requested !== '') {
            $requested = trim($requested);
            if (preg_match('/^[0-9a-f]{40}$/', $requested) === 1 || (str_starts_with($requested, 'refs/') && !str_contains($requested, '*') && self::matches($rule, $requested))) {
                return $requested;
            }
            throw new ProblemException(422, 'stack.ref_not_matching', ['rule' => $rule]);
        }
        self::isPattern($rule) && throw new ProblemException(422, 'stack.ref_concrete_needed', ['rule' => $rule]);

        return $rule;
    }

    /** The command the operator runs on the server; the fingerprint is read there from the key file, never from the panel. */
    public static function approveCommand(Stack $stack): string
    {
        return sprintf('sudo opennexus stacks approve %s --repo %s --ref %s', $stack->stackId(), $stack->getRepo(), self::shellQuote($stack->getRef()));
    }

    /** `sudo opennexus images approve 'key' 'key'` for the given `registry/name@sha256:…` keys */
    public static function imagesCommand(array $keys): string
    {
        return 'sudo opennexus images approve '.implode(' ', array_map(static fn (string $k): string => "'".str_replace("'", "'\\''", $k)."'", array_values($keys)));
    }

    private static function shellQuote(string $v): string
    {
        return preg_match('#^[A-Za-z0-9._/@:+=,-]+$#', $v) === 1 ? $v : "'".str_replace("'", "'\\''", $v)."'";
    }
}
