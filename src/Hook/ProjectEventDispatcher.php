<?php

declare(strict_types=1);

namespace YiiPress\Hook;

use Psr\EventDispatcher\EventDispatcherInterface;
use YiiPress\Content\Parser\InvalidContentConfigException;

/**
 * @internal
 */
final readonly class ProjectEventDispatcher implements EventDispatcherInterface
{
    private const array EVENTS = [
        BuildStartedEvent::class,
        BuildFinishedEvent::class,
        RenderStartedEvent::class,
        RenderFinishedEvent::class,
    ];

    /**
     * @param array<string, list<callable>> $listeners
     */
    private function __construct(
        private ?EventDispatcherInterface $application,
        private array $listeners,
    ) {}

    /**
     * @param list<string> $plugins
     */
    public static function load(
        string $contentDir,
        array $plugins,
        ?EventDispatcherInterface $application,
    ): ?EventDispatcherInterface {
        if ($plugins === []) {
            return $application;
        }

        $config = $contentDir . '/config.yaml';
        $directory = $contentDir . '/lifecycle-plugins';
        $root = realpath($directory);
        $listeners = [];
        $loaded = [];
        foreach ($plugins as $plugin) {
            $file = realpath($directory . '/' . $plugin);
            if (
                $root === false || is_link($directory) || $file === false || !is_file($file)
                || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !str_ends_with($file, '.php')
            ) {
                throw new InvalidContentConfigException(
                    "Lifecycle plugin must be a PHP file inside lifecycle-plugins/: $plugin",
                    $config,
                );
            }
            if (isset($loaded[$file])) {
                throw new InvalidContentConfigException("Duplicate lifecycle plugin: $plugin", $config);
            }
            $loaded[$file] = true;
            $registration = (static fn(string $path): mixed => require $path)($file);
            if (!is_array($registration) || ($registration['version'] ?? null) !== 1) {
                throw new InvalidContentConfigException("Expected lifecycle plugin registration version 1 in $plugin.", $config);
            }
            $hooks = $registration['listeners'] ?? null;
            if (!is_array($hooks) || $hooks === []) {
                throw new InvalidContentConfigException("Lifecycle plugin must return an event map: $plugin", $config);
            }
            foreach ($hooks as $event => $listener) {
                if (!in_array($event, self::EVENTS, true) || !is_callable($listener)) {
                    throw new InvalidContentConfigException(
                        "Invalid lifecycle listener for '$event' in $plugin.",
                        $config,
                        'Map a YiiPress build or render event class to a callable.',
                    );
                }
                $listeners[$event][] = $listener;
            }
        }

        return new self($application, $listeners);
    }

    public function dispatch(object $event): object
    {
        $this->application?->dispatch($event);
        foreach ($this->listeners[$event::class] ?? [] as $listener) {
            $listener($event);
        }

        return $event;
    }
}
