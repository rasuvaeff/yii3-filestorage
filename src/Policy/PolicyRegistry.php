<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Policy;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceAuthority;

/**
 * Resolves the {@see UploadPolicy} of a group, falling back to the wildcard.
 *
 * @api
 */
final readonly class PolicyRegistry
{
    /** Key of the policy applied to any group without one of its own. */
    public const string WILDCARD = '*';

    /**
     * Everything {@see self::fromArray()} understands. Anything else is a typo,
     * and a typo here fails *open*: `allowedMimeType` without the `s` would
     * leave the allow-list empty, which this package reads as "accept
     * anything". Silently ignoring an unknown key turns a one-character
     * mistake into an open upload endpoint.
     */
    private const array OPTIONS = [
        'allowedMimeTypes',
        'maxBytes',
        'maxPixels',
        'requireImageDimensions',
        'referencesOwnedBy',
    ];

    /** @var array<non-empty-string, UploadPolicy> */
    private array $policies;

    private UploadPolicy $fallback;

    /**
     * @param array<non-empty-string, UploadPolicy> $policies Group name => policy.
     *        The {@see self::WILDCARD} key, if present, becomes the fallback.
     */
    public function __construct(array $policies = [])
    {
        $this->fallback = $policies[self::WILDCARD] ?? new UploadPolicy();
        unset($policies[self::WILDCARD]);
        $this->policies = $policies;
    }

    /**
     * Builds the registry from a `params` array.
     *
     * Lives here rather than in `config/di.php` because that file is covered by
     * neither the style checker, nor psalm, nor the tests — so anything with a
     * branch in it belongs on this side of the boundary.
     *
     * @param array<array-key, mixed> $config Group name => policy array. Untrusted
     *        shape: an application writes it by hand.
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $config): self
    {
        $policies = [];
        foreach ($config as $group => $policy) {
            if (!\is_string($group) || $group === '') {
                throw new InvalidArgumentException('Upload policy group names must be non-empty strings');
            }
            if (!\is_array($policy)) {
                throw new InvalidArgumentException("Upload policy for group \"{$group}\" must be an array");
            }

            $policies[$group] = self::policyFromArray($group, $policy);
        }

        return new self($policies);
    }

    /**
     * The groups whose references the application owns, or null when the
     * fallback policy says so too: then any group this registry does not name
     * is one, and no list can stand for them.
     *
     * @internal
     *
     * @return list<non-empty-string>|null
     */
    public function applicationOwnedGroups(): ?array
    {
        if ($this->fallback->referencesOwnedBy === ReferenceAuthority::Application) {
            return null;
        }

        return array_keys(array_filter(
            $this->policies,
            static fn(UploadPolicy $policy): bool => $policy->referencesOwnedBy === ReferenceAuthority::Application,
        ));
    }

    /**
     * @param non-empty-string $groupName
     */
    public function for(string $groupName): UploadPolicy
    {
        return $this->policies[$groupName] ?? $this->fallback;
    }

    /**
     * @param non-empty-string $group
     * @param array<array-key, mixed> $policy
     */
    private static function policyFromArray(string $group, array $policy): UploadPolicy
    {
        foreach (array_keys($policy) as $option) {
            if (!\is_string($option) || !\in_array($option, self::OPTIONS, strict: true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown upload policy option "%s" for group "%s". Known options: %s',
                    \is_string($option) ? $option : (string) $option,
                    $group,
                    implode(', ', self::OPTIONS),
                ));
            }
        }

        $allowed = $policy['allowedMimeTypes'] ?? [];
        if (!\is_array($allowed)) {
            throw new InvalidArgumentException("allowedMimeTypes for group \"{$group}\" must be a list");
        }

        $mimeTypes = [];
        foreach ($allowed as $mimeType) {
            if (!\is_string($mimeType)) {
                throw new InvalidArgumentException("allowedMimeTypes for group \"{$group}\" must contain strings");
            }
            $mimeTypes[] = $mimeType;
        }

        $defaults = new UploadPolicy();

        return new UploadPolicy(
            allowedMimeTypes: $mimeTypes,
            maxBytes: self::intOption($policy, 'maxBytes', $defaults->maxBytes, $group),
            maxPixels: self::intOption($policy, 'maxPixels', $defaults->maxPixels, $group),
            requireImageDimensions: self::boolOption($policy, 'requireImageDimensions', default: false, group: $group),
            referencesOwnedBy: self::authorityOption($policy, $group),
        );
    }

    /**
     * A wrong value fails here rather than falling back to `rows`: a group the
     * operator meant to hand to the application would otherwise silently keep
     * every row forever.
     *
     * @param array<array-key, mixed> $policy
     * @param non-empty-string $group
     */
    private static function authorityOption(array $policy, string $group): ReferenceAuthority
    {
        if (!isset($policy['referencesOwnedBy'])) {
            return ReferenceAuthority::Rows;
        }

        $authority = \is_string($policy['referencesOwnedBy'])
            ? ReferenceAuthority::tryFrom($policy['referencesOwnedBy'])
            : null;
        if ($authority === null) {
            throw new InvalidArgumentException(sprintf(
                'referencesOwnedBy for group "%s" must be one of: %s',
                $group,
                implode(', ', array_map(static fn(ReferenceAuthority $a): string => $a->value, ReferenceAuthority::cases())),
            ));
        }

        return $authority;
    }

    /**
     * `'true'` is not `true`. Coercing it would give an operator who wrote a
     * string the opposite of what they asked for, silently.
     *
     * @param array<array-key, mixed> $policy
     * @param non-empty-string $key
     * @param non-empty-string $group
     */
    private static function boolOption(array $policy, string $key, bool $default, string $group): bool
    {
        $value = $policy[$key] ?? $default;
        if (!\is_bool($value)) {
            throw new InvalidArgumentException("{$key} for group \"{$group}\" must be a boolean");
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $policy
     * @param non-empty-string $key
     * @param non-empty-string $group
     */
    private static function intOption(array $policy, string $key, int $default, string $group): int
    {
        $value = $policy[$key] ?? $default;
        if (!\is_int($value)) {
            throw new InvalidArgumentException("{$key} for group \"{$group}\" must be an integer");
        }

        return $value;
    }
}
