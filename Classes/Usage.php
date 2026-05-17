<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core;

use DeepL\DeepLException;
use DeepL\Usage as DeepLUsage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WebVision\Deepltranslate\Core\Client\DeepLClientFactoryInterface;

/**
 * Default implementation of {@see UsageInterface} to provide Usage statistics fetch using the DeepL API.
 *
 * The DeepL API call is wrapped in the `deepltranslate_core` TYPO3 cache to keep the BE responsive:
 * the SystemInformation toolbar invokes this on every backend request, so a 500-700 ms round-trip
 * (or worse: 5+ s on failure with the SDK's backoff retries) would otherwise hit every BE page render.
 * Cached results are invalidated explicitly by {@see Hooks\UsageProcessAfterFinishHook} after a real
 * translation so the counter stays in sync.
 *
 * @internal and not part of public API.
 */
#[AsAlias(id: UsageInterface::class, public: true)]
final class Usage extends AbstractClient implements UsageInterface
{
    private const CACHE_KEY = 'current_usage';
    private const CACHE_TTL = 300;            // 5 minutes for valid usage data
    private const NEGATIVE_CACHE_TTL = 60;    // 1 minute for transient API errors
    private const NEGATIVE_MARKER = '__no_usage__';

    private ?FrontendInterface $cache = null;

    /**
     * @internal
     * @todo typo3/cms-core:>=13.4.29 Replace constructor with `inject*()` methods in {@see AbstractClient},
     *       link: https://review.typo3.org/c/Packages/TYPO3.CMS/+/89244
     *
     * Note: {@see ClientInterface} pins the constructor signature, so the cache
     * frontend is resolved lazily via GeneralUtility rather than injected.
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected DeepLClientFactoryInterface $clientFactory,
    ) {}

    public function getUsage(): ?DeepLUsage
    {
        $cache = $this->getCache();
        $cached = $cache->get(self::CACHE_KEY);
        if ($cached === self::NEGATIVE_MARKER) {
            return null;
        }
        if ($cached instanceof DeepLUsage) {
            return $cached;
        }

        try {
            $usage = $this->client()->getUsage();
        } catch (DeepLException $exception) {
            $this->logger->error(sprintf(
                '%s (%d)',
                $exception->getMessage(),
                $exception->getCode()
            ));
            // Negative-cache the failure too — otherwise every BE request would
            // re-hit the failing DeepL endpoint and pay full backoff again.
            $cache->set(self::CACHE_KEY, self::NEGATIVE_MARKER, [], self::NEGATIVE_CACHE_TTL);
            return null;
        }

        $cache->set(self::CACHE_KEY, $usage, [], self::CACHE_TTL);
        return $usage;
    }

    /**
     * Drops the cached usage so the next {@see getUsage()} re-fetches from DeepL.
     * Called by {@see Hooks\UsageProcessAfterFinishHook} right after a real translation
     * so the counter visible in the SystemInformation toolbar reflects the new state.
     */
    public function invalidateCache(): void
    {
        $this->getCache()->remove(self::CACHE_KEY);
    }

    private function getCache(): FrontendInterface
    {
        return $this->cache ??= GeneralUtility::makeInstance(CacheManager::class)->getCache('deepltranslate_core');
    }
}
