<?php
declare(strict_types=1);

namespace Navigator;

use Compass\DefaultUrlStrategy;
use Compass\Url;
use Compass\UrlStrategy;

/**
 * @internal
 * @phpstan-type UrlState array{
 *     owner: \WeakReference<self>,
 *     strategy: ?\WeakReference<UrlStrategy>,
 *     base: ?string,
 *     authority: ?string
 * }
 */
final class InjectedUrlBase
{
    private const array BASE_KEYS = [
        Url::SCHEME => true,
        Url::HOST => true,
        Url::PORT => true,
        Url::USER => true,
        Url::PASSWORD => true,
    ];

    /** @var \WeakMap<Url, UrlState>|null */
    private static ?\WeakMap $owners = null;

    /** @var array<key-of<self::BASE_KEYS>, string> */
    private array $components;
    private bool $idn;
    private ?bool $restoreIdn = null;
    private ?Url $ownedUrl = null;
    private ?Url $template = null;

    public function __construct(Url $url, string $source, bool $exposed)
    {
        $url->setSource($source);
        $this->capture($url);
        if ($exposed) {
            $this->remember($url);
        }
    }

    public function __wakeup(): void
    {
        // Reconnect the live URL so edits made just before serialization win
        // over the last snapshot. A shared external URL has no internal owner.
        if ($this->ownedUrl !== null) {
            $this->register($this->ownedUrl, rendered: false);
        }
        if ($this->template !== null) {
            $this->register($this->template, rendered: true);
        }
    }

    private function capture(Url $url): void
    {
        // A caller may keep editing the rendered URL until ownership changes.
        if ($this->ownedUrl === $url) {
            $this->preserveForNestedBuild($url);
        }
        if ($this->restoreIdn !== null) {
            $url->setConversionIdnToAscii($this->restoreIdn);
            $this->restoreIdn = null;
        }
        $components = self::baseComponents($url->getAll());
        $idn = $url->isConversionIdnToAscii();
        if ($this->template !== null && (
            $this->components !== $components || $this->idn !== $idn
            || $this->template->getUpdateStrategy() !== $url->getUpdateStrategy()
        )) {
            $this->template = null;
        }
        $this->components = $components;
        $this->idn = $idn;
    }

    /**
     * @param array<string, mixed> $items
     * @return array<key-of<self::BASE_KEYS>, string>
     */
    private static function baseComponents(array $items): array
    {
        return \array_filter(\array_intersect_key($items, self::BASE_KEYS), \is_string(...));
    }

    public static function release(Url $url, ?self $next): void
    {
        $owner = (self::$owners[$url]['owner'] ?? null)?->get();
        if ($owner !== null && $owner !== $next) {
            // Preserve caller edits before another builder or buildExternal()
            // resets the shared URL, even if the next source is invalid.
            $owner->capture($url);
            $owner->ownedUrl = null;
            unset(self::$owners[$url]);
        }
    }

    public function afterRender(Url $url, bool $previousIdn): void
    {
        $this->restoreIdn = $url->isConversionIdnToAscii() === $previousIdn ? null : $previousIdn;
    }

    public function templateFor(UrlStrategy $strategy): ?Url
    {
        return $this->template?->getUpdateStrategy() === $strategy ? $this->template : null;
    }

    public function canReuse(Url $url): bool
    {
        // Only Compass's concrete getters are safe to call before entering a build.
        if ($url !== $this->ownedUrl || $url::class !== Url::class) {
            return false;
        }
        $state = self::$owners[$url] ?? null;
        return $state !== null && $this->isCurrent($url, $state);
    }

    /** @param UrlState $state */
    private function isCurrent(Url $url, array $state): bool
    {
        // Setters can change raw components without refreshing the rendered
        // base. The caller can also install a strategy without editing any fields.
        return $this->restoreIdn === null
            && $state['strategy']?->get() === $url->getUpdateStrategy()
            && $state['base'] === $url->getBaseUrl()
            && $state['authority'] === $url->getAuthority()
            && $this->idn === $url->isConversionIdnToAscii()
            && $this->components === \array_intersect_key($url->getAll(), self::BASE_KEYS);
    }

    public function restore(Url $url, bool $exposed): void
    {
        // Direct edits by the caller belong to this builder and its shallow clones.
        $state = self::$owners[$url] ?? null;
        if ($state !== null && $state['owner']->get() === $this) {
            if (!$exposed || $this->isCurrent($url, $state)) {
                return;
            }
            $this->capture($url);
        }

        // Replaying setSource() here would invoke the strategy on a discarded
        // path and query, which can recursively start another build.
        $url->reset()->setConversionIdnToAscii($this->idn);
        self::applyBase($url, $this->components);
        // Providers can read getBaseUrl() on the injected object. Do not
        // render an absolute URL until the requested path is ready.
        if ($exposed) {
            // Retain the caller's next correction even if validation fails.
            $this->remember($url, rendered: false);
            $url->updateSource(false);
            $this->remember($url);
        }
    }

    /** @param array<key-of<self::BASE_KEYS>, string> $components */
    private static function applyBase(Url $url, array $components): void
    {
        // setAll() fills absent components with empty strings visible to strategies.
        foreach ($components as $key => $value) {
            match ($key) {
                Url::SCHEME => $url->setScheme($value),
                Url::HOST => $url->setHost($value),
                Url::PORT => $url->setPort($value),
                Url::USER => $url->setUser($value),
                Url::PASSWORD => $url->setPassword($value),
            };
        }
    }

    private function register(Url $url, bool $rendered): void
    {
        // The weak references belong to the live object, outside the serialized builder.
        self::$owners ??= new \WeakMap();
        self::$owners[$url] = [
            'owner' => \WeakReference::create($this),
            'strategy' => $rendered ? \WeakReference::create($url->getUpdateStrategy()) : null,
            'base' => $rendered ? $url->getBaseUrl() : null,
            'authority' => $rendered ? $url->getAuthority() : null,
        ];
    }

    private function remember(Url $url, bool $rendered = true): void
    {
        $this->ownedUrl = $url;
        $this->register($url, $rendered);
        if ($rendered) {
            $this->template = null;
        }
    }

    public function preserveForNestedBuild(Url $url): Url
    {
        // A strategy can request a link in updateBaseUrl() itself. Keep the
        // rendered base until the original URL has been restored successfully.
        if ($this->template === null && $url->getUpdateStrategy()::class !== DefaultUrlStrategy::class) {
            $this->template = self::copyUrl($url);
            $this->template->clearRelativeUrl();
        }
        return $this->template ?? $url;
    }

    public static function copyUrl(Url $url): Url
    {
        $copy = clone $url;
        if (isset(self::$owners[$url])) {
            self::$owners[$copy] = self::$owners[$url];
        }
        return $copy;
    }
}
