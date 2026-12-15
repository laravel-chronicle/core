<?php

declare(strict_types=1);

namespace Chronicle\Anchoring;

use Chronicle\Contracts\AnchorProvider;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves anchor providers from chronicle.anchoring config, mirroring the
 * signing KeyRing/factory. Anchoring is opt-in (enabled defaults to false).
 */
readonly class AnchorManager
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected Container $container,
        protected array $config,
    ) {
        //
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false);
    }

    /**
     * @return list<string>
     */
    public function providerNames(): array
    {
        /** @var array<string, mixed> $providers */
        $providers = $this->config['providers'] ?? [];

        return array_keys($providers);
    }

    /**
     * The checkpoints known to be gone whose anchors the provider's record
     * still holds, from its missing_checkpoints config, such as after a
     * database restore.
     *
     * @return list<string>
     */
    public function missingCheckpoints(string $name): array
    {
        /** @var array<string, mixed> $providers */
        $providers = $this->config['providers'] ?? [];
        $provider = $providers[$name] ?? null;
        $ids = is_array($provider) ? ($provider['missing_checkpoints'] ?? []) : [];

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    public function provider(string $name): AnchorProvider
    {
        /** @var array<string, mixed> $providers */
        $providers = $this->config['providers'] ?? [];

        if (! isset($providers[$name]) || ! is_array($providers[$name])) {
            throw new InvalidArgumentException("Unknown Chronicle anchor provider [$name].");
        }

        /** @var array<string, mixed> $providerConfig */
        $providerConfig = $providers[$name];
        $class = $providerConfig['provider'] ?? null;

        if (! is_string($class) || ! is_a($class, AnchorProvider::class, true)) {
            throw new InvalidArgumentException(
                "Chronicle anchor provider [$name] must implement ".AnchorProvider::class.'.'
            );
        }

        /** @var AnchorProvider */
        return $this->container->makeWith($class, ['config' => $providerConfig]);
    }

    /**
     * @return array<string, AnchorProvider>
     */
    public function providers(): array
    {
        $resolved = [];

        foreach ($this->providerNames() as $name) {
            $resolved[$name] = $this->provider($name);
        }

        return $resolved;
    }
}
