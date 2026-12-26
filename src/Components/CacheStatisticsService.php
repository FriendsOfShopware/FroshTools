<?php

declare(strict_types=1);

namespace Frosh\Tools\Components;

use Frosh\Tools\Components\Queue\QueueAdapter;
use Frosh\Tools\Components\Queue\QueueRegistry;
use Frosh\Tools\Components\Queue\RedisQueueAdapter;
use Frosh\Tools\DependencyInjection\RedisConnectionCompilerPass;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

class CacheStatisticsService
{
    /**
     * @param ServiceProviderInterface<object> $redisConnections
     */
    public function __construct(
        private readonly CacheRegistry $cacheRegistry,
        private readonly QueueRegistry $queueRegistry,
        #[AutowireLocator(RedisConnectionCompilerPass::TAG, indexAttribute: 'key')]
        private readonly ServiceProviderInterface $redisConnections,
    ) {
    }

    /**
     * @return array{enabled: bool, hitRate: float, hits: int, misses: int, usedMemory: int, freeMemory: int, wastedMemory: int, wastedPercentage: float, cachedScripts: int, maxCachedScripts: int, internedStringsUsedMemory: int, internedStringsFreeMemory: int, lastRestart: string|null}|null
     */
    public function getOpcacheStatistics(): ?array
    {
        if (!\function_exists('opcache_get_status')) {
            return null;
        }

        $status = opcache_get_status(false);

        if ($status === false) {
            return null;
        }

        $config = \function_exists('opcache_get_configuration') ? opcache_get_configuration() : false;

        $memory = $status['memory_usage'] ?? [];
        $stats = $status['opcache_statistics'] ?? [];
        $interned = $status['interned_strings_usage'] ?? [];

        $hits = (int) ($stats['hits'] ?? 0);
        $misses = (int) ($stats['misses'] ?? 0);
        $total = $hits + $misses;

        // opcache_get_status() derives used_memory and current_wasted_percentage from
        // ZCG(accel_directives).memory_consumption, which is 0 in ZTS worker threads
        // started after OPcache startup (e.g. FrankenPHP). That yields negative used
        // memory and INF/NaN percentages, so use the raw INI value instead.
        $freeMemory = (int) ($memory['free_memory'] ?? 0);
        $wastedMemory = (int) ($memory['wasted_memory'] ?? 0);
        $totalMemory = (int) \ini_get('opcache.memory_consumption') * 1024 * 1024;
        if ($totalMemory > 0) {
            $usedMemory = max(0, $totalMemory - $freeMemory - $wastedMemory);
        } else {
            $usedMemory = max(0, (int) ($memory['used_memory'] ?? 0));
            $totalMemory = $usedMemory + $wastedMemory + $freeMemory;
        }

        $maxScripts = 0;
        if ($config !== false) {
            $maxScripts = (int) $config['directives']['opcache.max_accelerated_files'];
        }
        if ($maxScripts <= 0) {
            $maxScripts = (int) \ini_get('opcache.max_accelerated_files');
        }

        $lastRestart = null;
        if (isset($stats['last_restart_time']) && $stats['last_restart_time'] > 0) {
            $lastRestart = (new \DateTimeImmutable('@' . $stats['last_restart_time']))->format('c');
        }

        return [
            'enabled' => (bool) ($status['opcache_enabled'] ?? false),
            'hitRate' => $total > 0 ? round($hits / $total * 100, 2) : 0.0,
            'hits' => $hits,
            'misses' => $misses,
            'usedMemory' => $usedMemory,
            'freeMemory' => $freeMemory,
            'wastedMemory' => $wastedMemory,
            'totalMemory' => $totalMemory,
            'wastedPercentage' => $totalMemory > 0 ? round($wastedMemory / $totalMemory * 100, 2) : 0.0,
            'cachedScripts' => (int) ($stats['num_cached_scripts'] ?? 0),
            'maxCachedScripts' => $maxScripts,
            'internedStringsUsedMemory' => (int) ($interned['used_memory'] ?? 0),
            'internedStringsFreeMemory' => (int) ($interned['free_memory'] ?? 0),
            'lastRestart' => $lastRestart,
        ];
    }

    /**
     * @return array{enabled: bool, hitRate: float, hits: int, misses: int, usedMemory: int, availableMemory: int, entries: int, fragmentation: float}|null
     */
    public function getApcuStatistics(): ?array
    {
        if (!\function_exists('apcu_cache_info') || !\function_exists('apcu_sma_info')) {
            return null;
        }

        $cacheInfo = apcu_cache_info(true);
        // Pass limited=false so block_lists is populated; needed for the fragmentation metric.
        $smaInfo = apcu_sma_info(false);

        if ($cacheInfo === false || $smaInfo === false) {
            return null;
        }

        $hits = (int) ($cacheInfo['num_hits'] ?? 0);
        $misses = (int) ($cacheInfo['num_misses'] ?? 0);
        $total = $hits + $misses;

        $availableMemory = (int) ($smaInfo['avail_mem'] ?? 0);
        $totalSegSize = (int) ($smaInfo['num_seg'] ?? 1) * (int) ($smaInfo['seg_size'] ?? 0);
        $usedMemory = $totalSegSize - $availableMemory;

        $fragmentation = $this->calculateApcuFragmentation($smaInfo);

        return [
            'enabled' => true,
            'hitRate' => $total > 0 ? round($hits / $total * 100, 2) : 0.0,
            'hits' => $hits,
            'misses' => $misses,
            'usedMemory' => max(0, $usedMemory),
            'availableMemory' => $availableMemory,
            'entries' => (int) ($cacheInfo['num_entries'] ?? 0),
            'fragmentation' => $fragmentation,
        ];
    }

    /**
     * PHP-FPM pool status. fpm_get_status() is only defined when the current request is served
     * by the FPM SAPI, so this returns null under CLI, cli-server or other SAPIs.
     *
     * @return array{pool: string, processManager: string, uptime: int, acceptedConnections: int, listenQueue: int, maxListenQueue: int, idleProcesses: int, activeProcesses: int, totalProcesses: int, maxActiveProcesses: int, maxChildrenReached: int, slowRequests: int}|null
     */
    public function getFpmStatistics(): ?array
    {
        if (!\function_exists('fpm_get_status')) {
            return null;
        }

        $status = fpm_get_status();

        if (!\is_array($status)) {
            return null;
        }

        return [
            'pool' => (string) $status['pool'],
            'processManager' => (string) $status['process-manager'],
            'uptime' => (int) $status['start-since'],
            'acceptedConnections' => (int) $status['accepted-conn'],
            'listenQueue' => (int) $status['listen-queue'],
            'maxListenQueue' => (int) $status['max-listen-queue'],
            'idleProcesses' => (int) $status['idle-processes'],
            'activeProcesses' => (int) $status['active-processes'],
            'totalProcesses' => (int) $status['total-processes'],
            'maxActiveProcesses' => (int) $status['max-active-processes'],
            'maxChildrenReached' => (int) $status['max-children-reached'],
            'slowRequests' => (int) $status['slow-requests'],
        ];
    }

    /**
     * One entry per Redis server. usedBy lists everything in Shopware that is connected to it.
     *
     * @return list<array{name: string, usedBy: non-empty-list<string>, version: string, uptime: int, hits: int, misses: int, hitRate: float, usedMemory: int, peakMemory: int, maxMemory: int, evictedKeys: int, expiredKeys: int, totalKeys: int, connectedClients: int, opsPerSec: int}>
     */
    public function getRedisStatistics(): array
    {
        $servers = [];

        foreach ($this->getRedisConnectionFactories() as $name => $connect) {
            try {
                $redis = $connect();
                if (!$redis instanceof \Redis) {
                    continue;
                }

                // getHost()/getPort() can trigger a lazy connect on Symfony's RedisProxy,
                // and info() can fail on an unreachable connection. Both must be guarded so a
                // single bad connection degrades gracefully instead of 500ing the whole endpoint.
                $connectionId = $redis->getHost() . ':' . $redis->getPort();
                if (isset($servers[$connectionId])) {
                    $servers[$connectionId]['usedBy'][] = $name;

                    continue;
                }

                $info = $redis->info();
            } catch (\Throwable) {
                continue;
            }

            if (!\is_array($info)) {
                continue;
            }

            $servers[$connectionId] = ['info' => $info, 'usedBy' => [$name]];
        }

        $result = [];

        foreach ($servers as ['info' => $info, 'usedBy' => $usedBy]) {
            $hits = (int) ($info['keyspace_hits'] ?? 0);
            $misses = (int) ($info['keyspace_misses'] ?? 0);
            $total = $hits + $misses;

            $totalKeys = 0;
            foreach ($info as $key => $value) {
                if (\str_starts_with($key, 'db') && \is_string($value) && preg_match('/keys=(\d+)/', $value, $matches)) {
                    $totalKeys += (int) $matches[1];
                }
            }

            $result[] = [
                'name' => $usedBy[0],
                'usedBy' => $usedBy,
                'version' => (string) ($info['redis_version'] ?? 'unknown'),
                'uptime' => (int) ($info['uptime_in_seconds'] ?? 0),
                'hits' => $hits,
                'misses' => $misses,
                'hitRate' => $total > 0 ? round($hits / $total * 100, 2) : 0.0,
                'usedMemory' => (int) ($info['used_memory'] ?? 0),
                'peakMemory' => (int) ($info['used_memory_peak'] ?? 0),
                'maxMemory' => (int) ($info['maxmemory'] ?? 0),
                'evictedKeys' => (int) ($info['evicted_keys'] ?? 0),
                'expiredKeys' => (int) ($info['expired_keys'] ?? 0),
                'totalKeys' => $totalKeys,
                'connectedClients' => (int) ($info['connected_clients'] ?? 0),
                'opsPerSec' => (int) ($info['instantaneous_ops_per_sec'] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @return array<string, \Closure(): object>
     */
    private function getRedisConnectionFactories(): array
    {
        $factories = [];

        foreach ($this->cacheRegistry->all() as $name => $adapter) {
            $factories[$name] = $adapter->getRedisOrFail(...);
        }

        foreach ($this->getQueueAdapters() as $name => $adapter) {
            if ($adapter instanceof RedisQueueAdapter) {
                $factories['messenger.transport.' . $name] = $adapter->getRedisConnection(...);
            }
        }

        foreach (array_keys($this->redisConnections->getProvidedServices()) as $name) {
            $factories[$name] = fn (): object => $this->redisConnections->get($name);
        }

        return $factories;
    }

    /**
     * @return array<string, QueueAdapter>
     */
    private function getQueueAdapters(): array
    {
        try {
            return $this->queueRegistry->all();
        } catch (\Throwable) {
            // A single misconfigured transport must not hide the other Redis connections
            return [];
        }
    }

    /**
     * True heap fragmentation: how scattered the free memory is across non-contiguous blocks.
     * 0% when all free memory is a single contiguous block, approaching 100% when it is split
     * into many small blocks. This is independent of how full the cache is.
     *
     * @param array<string, mixed> $smaInfo result of apcu_sma_info(false)
     */
    private function calculateApcuFragmentation(array $smaInfo): float
    {
        $blockLists = $smaInfo['block_lists'] ?? null;
        if (!\is_array($blockLists)) {
            return 0.0;
        }

        $freeTotal = 0;
        $largestBlock = 0;
        foreach ($blockLists as $blocks) {
            if (!\is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $block) {
                $size = (int) ($block['size'] ?? 0);
                $freeTotal += $size;
                if ($size > $largestBlock) {
                    $largestBlock = $size;
                }
            }
        }

        if ($freeTotal <= 0) {
            return 0.0;
        }

        return round(($freeTotal - $largestBlock) / $freeTotal * 100, 2);
    }
}
