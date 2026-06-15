<?php

declare(strict_types=1);

namespace BitOne\PhpMemInfo\Analyzer;

/**
 * Core analysis context that loads a php-meminfo dump and provides
 * graph traversal, orphan detection, cycle finding, and size computation.
 *
 * Dump format (php-meminfo JSON):
 * {
 *   "header": { "memory_usage": ..., "memory_usage_real": ... },
 *   "items": {
 *     "0x7f...": {
 *       "type": "object",
 *       "class": "App\\SomeClass",
 *       "size": 72,
 *       "symbol_name": "$variableName",  // only for root-level vars
 *       "is_root": true,
 *       "children": {
 *         "propertyName": "0x7f..."
 *       }
 *     },
 *     ...
 *   }
 * }
 */
class AnalysisContext
{
    /** @var array<string, array> Raw items from the dump, keyed by address */
    private array $items = [];

    /** @var array Header metadata from the dump */
    private array $header = [];

    /** @var array<string, string[]> Reverse index: address -> list of addresses that reference it */
    private array $reverseRefs = [];

    /** @var array<string, bool>|null Cached set of orphaned addresses */
    private ?array $orphans = null;

    /** @var array<string, int>|null Cached deep sizes */
    private ?array $deepSizes = null;

    /**
     * Load a dump file and build internal indexes.
     */
    public function load(string $filePath): void
    {
        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new \RuntimeException("Cannot read file: {$filePath}");
        }

        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->header = $data['header'] ?? [];
        $this->items = $data['items'] ?? [];
        $this->reverseRefs = [];
        $this->orphans = null;
        $this->deepSizes = null;

        // Build reverse reference index
        foreach ($this->items as $addr => $item) {
            $children = $item['children'] ?? [];
            foreach ($children as $childAddr) {
                $this->reverseRefs[$childAddr][] = $addr;
            }
        }
    }

    /**
     * Load from already-parsed data (for diff operations with two contexts).
     */
    public function loadData(array $header, array $items): void
    {
        $this->header = $header;
        $this->items = $items;
        $this->reverseRefs = [];
        $this->orphans = null;
        $this->deepSizes = null;

        foreach ($this->items as $addr => $item) {
            $children = $item['children'] ?? [];
            foreach ($children as $childAddr) {
                $this->reverseRefs[$childAddr][] = $addr;
            }
        }
    }

    public function getHeader(): array
    {
        return $this->header;
    }

    public function getItems(): array
    {
        return $this->items;
    }

    public function getItem(string $address): ?array
    {
        return $this->items[$address] ?? null;
    }

    public function getItemCount(): int
    {
        return count($this->items);
    }

    /**
     * Get human-readable label for an item (class name for objects, type otherwise).
     */
    public function getItemLabel(string $address): string
    {
        $item = $this->items[$address] ?? null;
        if ($item === null) {
            return '(unknown)';
        }

        if (($item['type'] ?? '') === 'object') {
            return $item['class'] ?? '(anonymous object)';
        }

        $type = $item['type'] ?? 'unknown';
        if (isset($item['symbol_name'])) {
            return $type . ' ' . $item['symbol_name'];
        }

        return $type;
    }

    /**
     * Get all children addresses of an item.
     *
     * @return array<string, string> property/key name => child address
     */
    public function getChildren(string $address): array
    {
        return $this->items[$address]['children'] ?? [];
    }

    /**
     * Get all parent addresses (items that reference this address).
     *
     * @return string[]
     */
    public function getParents(string $address): array
    {
        return $this->reverseRefs[$address] ?? [];
    }

    /**
     * Check whether an item is a root (has a symbol_name or is_root flag).
     */
    public function isRoot(string $address): bool
    {
        $item = $this->items[$address] ?? null;
        if ($item === null) {
            return false;
        }

        return !empty($item['is_root']) || isset($item['symbol_name']);
    }

    /**
     * Find all orphaned items: items not reachable from any root.
     *
     * Uses BFS from all roots to mark reachable items. Everything
     * not marked is orphaned.
     *
     * @return string[] Orphaned addresses
     */
    public function findOrphans(): array
    {
        if ($this->orphans !== null) {
            return array_keys($this->orphans);
        }

        // BFS from roots
        $reachable = [];
        $queue = [];

        foreach ($this->items as $addr => $item) {
            if ($this->isRoot($addr)) {
                $queue[] = $addr;
                $reachable[$addr] = true;
            }
        }

        for ($qi = 0; $qi < count($queue); $qi++) {
            $current = $queue[$qi];
            foreach ($this->getChildren($current) as $childAddr) {
                if (!isset($reachable[$childAddr]) && isset($this->items[$childAddr])) {
                    $reachable[$childAddr] = true;
                    $queue[] = $childAddr;
                }
            }
        }

        $this->orphans = [];
        foreach ($this->items as $addr => $_) {
            if (!isset($reachable[$addr])) {
                $this->orphans[$addr] = true;
            }
        }

        return array_keys($this->orphans);
    }

    /**
     * Check if a specific address is orphaned.
     */
    public function isOrphan(string $address): bool
    {
        if ($this->orphans === null) {
            $this->findOrphans();
        }

        return isset($this->orphans[$address]);
    }

    /**
     * Find a cycle starting from the given address using DFS.
     * Returns the cycle as an ordered list of [address, property] pairs,
     * or empty array if no cycle found.
     *
     * @return array<array{address: string, property: string}>
     */
    public function findCycle(string $startAddr): array
    {
        $visited = [];
        $path = [];

        return $this->dfsForCycle($startAddr, $visited, $path);
    }

    private function dfsForCycle(string $addr, array &$visited, array &$path): array
    {
        if (isset($visited[$addr])) {
            // Found a cycle - extract just the cycle portion
            $cycleStart = null;
            foreach ($path as $i => $step) {
                if ($step['address'] === $addr) {
                    $cycleStart = $i;
                    break;
                }
            }
            if ($cycleStart !== null) {
                return array_slice($path, $cycleStart);
            }
            return [];
        }

        $visited[$addr] = true;

        foreach ($this->getChildren($addr) as $prop => $childAddr) {
            if (!isset($this->items[$childAddr])) {
                continue;
            }
            $path[] = ['address' => $addr, 'property' => (string)$prop, 'target' => $childAddr];

            $cycle = $this->dfsForCycle($childAddr, $visited, $path);
            if (!empty($cycle)) {
                return $cycle;
            }

            array_pop($path);
        }

        // Allow revisiting from different paths
        unset($visited[$addr]);

        return [];
    }

    /**
     * Find the longest cycle reachable from the given address.
     *
     * @return array<array{address: string, property: string}>
     */
    public function findLongestCycle(string $startAddr): array
    {
        $allCycles = $this->findAllCycles($startAddr);
        if (empty($allCycles)) {
            return [];
        }

        usort($allCycles, fn(array $a, array $b) => count($b) - count($a));
        return $allCycles[0];
    }

    /**
     * Find ALL cycles reachable from the given address.
     * Limited to prevent excessive computation on large graphs.
     *
     * @return array<array<array{address: string, property: string}>>
     */
    public function findAllCycles(string $startAddr, int $maxCycles = 100): array
    {
        $cycles = [];
        $visited = [];
        $path = [];

        $this->dfsAllCycles($startAddr, $visited, $path, $cycles, $maxCycles);

        return $cycles;
    }

    private function dfsAllCycles(
        string $addr,
        array &$visited,
        array &$path,
        array &$cycles,
        int $maxCycles
    ): void {
        if (count($cycles) >= $maxCycles) {
            return;
        }

        if (isset($visited[$addr])) {
            // Extract cycle
            $cycleStart = null;
            foreach ($path as $i => $step) {
                if ($step['address'] === $addr) {
                    $cycleStart = $i;
                    break;
                }
            }
            if ($cycleStart !== null) {
                $cycles[] = array_slice($path, $cycleStart);
            }
            return;
        }

        $visited[$addr] = true;

        foreach ($this->getChildren($addr) as $prop => $childAddr) {
            if (!isset($this->items[$childAddr])) {
                continue;
            }
            $path[] = ['address' => $addr, 'property' => (string)$prop, 'target' => $childAddr];

            $this->dfsAllCycles($childAddr, $visited, $path, $cycles, $maxCycles);
            if (count($cycles) >= $maxCycles) {
                return;
            }

            array_pop($path);
        }

        unset($visited[$addr]);
    }

    /**
     * Find connected components among a set of addresses.
     * Treats children references as undirected edges within the given set.
     *
     * @param string[] $addresses
     * @return array<string[]> Each inner array is a connected component
     */
    public function findConnectedComponents(array $addresses): array
    {
        $addrSet = array_flip($addresses);
        $visited = [];
        $components = [];

        foreach ($addresses as $addr) {
            if (isset($visited[$addr])) {
                continue;
            }

            // BFS within the address set
            $component = [];
            $queue = [$addr];
            $visited[$addr] = true;

            for ($qi = 0; $qi < count($queue); $qi++) {
                $current = $queue[$qi];
                $component[] = $current;

                // Forward edges (children within set)
                foreach ($this->getChildren($current) as $childAddr) {
                    if (isset($addrSet[$childAddr]) && !isset($visited[$childAddr])) {
                        $visited[$childAddr] = true;
                        $queue[] = $childAddr;
                    }
                }

                // Reverse edges (parents within set)
                foreach ($this->getParents($current) as $parentAddr) {
                    if (isset($addrSet[$parentAddr]) && !isset($visited[$parentAddr])) {
                        $visited[$parentAddr] = true;
                        $queue[] = $parentAddr;
                    }
                }
            }

            $components[] = $component;
        }

        return $components;
    }

    /**
     * Compute the shallow size of an item.
     */
    public function getShallowSize(string $address): int
    {
        return (int)($this->items[$address]['size'] ?? 0);
    }

    /**
     * Compute deep (retained) sizes for all items.
     * Uses dominator-tree approximation: an item's deep size is its own size
     * plus the deep sizes of children that have ONLY this item as a parent.
     *
     * @return array<string, int>
     */
    public function computeDeepSizes(): array
    {
        if ($this->deepSizes !== null) {
            return $this->deepSizes;
        }

        $this->deepSizes = [];

        // Topological sort by reverse post-order (leaf-first)
        $order = $this->reversePostOrder();

        // Process leaves first
        foreach ($order as $addr) {
            $ownSize = $this->getShallowSize($addr);
            $retained = $ownSize;

            foreach ($this->getChildren($addr) as $childAddr) {
                if (!isset($this->items[$childAddr])) {
                    continue;
                }
                $parents = $this->getParents($childAddr);
                // Only count child's deep size if this is the sole parent
                if (count($parents) === 1 && $parents[0] === $addr) {
                    $retained += $this->deepSizes[$childAddr] ?? $this->getShallowSize($childAddr);
                }
            }

            $this->deepSizes[$addr] = $retained;
        }

        return $this->deepSizes;
    }

    /**
     * Compute the retained size of a specific cluster of addresses.
     * This is the total shallow size of all items in the cluster, plus
     * the shallow sizes of any items reachable ONLY through the cluster.
     *
     * @param string[] $clusterAddrs
     */
    public function computeClusterRetainedSize(array $clusterAddrs): int
    {
        $clusterSet = array_flip($clusterAddrs);
        $retained = [];

        // Start with all items in the cluster
        foreach ($clusterAddrs as $addr) {
            $retained[$addr] = true;
        }

        // BFS outward from cluster to find exclusively-retained items
        $queue = $clusterAddrs;
        for ($qi = 0; $qi < count($queue); $qi++) {
            $current = $queue[$qi];
            foreach ($this->getChildren($current) as $childAddr) {
                if (!isset($this->items[$childAddr]) || isset($retained[$childAddr])) {
                    continue;
                }

                // Check if ALL parents of this child are within the retained set
                $allParentsRetained = true;
                foreach ($this->getParents($childAddr) as $parentAddr) {
                    if (!isset($retained[$parentAddr])) {
                        $allParentsRetained = false;
                        break;
                    }
                }

                if ($allParentsRetained) {
                    $retained[$childAddr] = true;
                    $queue[] = $childAddr;
                }
            }
        }

        $totalSize = 0;
        foreach ($retained as $addr => $_) {
            $totalSize += $this->getShallowSize($addr);
        }

        return $totalSize;
    }

    /**
     * For a given set of addresses (a connected component / cycle cluster),
     * find the best edge to cut to maximize freed memory.
     *
     * Returns ['source' => addr, 'property' => name, 'target' => addr, 'freed_estimate' => bytes]
     *
     * Strategy: for each edge within the cluster, simulate removing it and
     * count how many objects in the cluster would become acyclic (no longer
     * part of any cycle). The edge whose removal frees the most memory wins.
     *
     * @param string[] $clusterAddrs
     */
    public function suggestCycleBreak(array $clusterAddrs): ?array
    {
        if (empty($clusterAddrs)) {
            return null;
        }

        $clusterSet = array_flip($clusterAddrs);
        $bestBreak = null;
        $bestFreed = 0;

        // Collect all intra-cluster edges
        $edges = [];
        foreach ($clusterAddrs as $addr) {
            foreach ($this->getChildren($addr) as $prop => $childAddr) {
                if (isset($clusterSet[$childAddr])) {
                    $edges[] = [
                        'source' => $addr,
                        'property' => (string)$prop,
                        'target' => $childAddr,
                    ];
                }
            }
        }

        // For small clusters, try each edge removal
        if (count($edges) <= 500) {
            foreach ($edges as $edge) {
                $freed = $this->simulateEdgeRemoval($clusterAddrs, $edge);
                if ($freed > $bestFreed) {
                    $bestFreed = $freed;
                    $bestBreak = $edge;
                }
            }
        } else {
            // For large clusters, use heuristic: prefer edges from objects with
            // highest fanout (most children) to objects with lowest fanin
            usort($edges, function (array $a, array $b) {
                $aScore = count($this->getChildren($a['source'])) - count($this->getParents($a['target']));
                $bScore = count($this->getChildren($b['source'])) - count($this->getParents($b['target']));
                return $bScore <=> $aScore;
            });

            // Only try top 50
            foreach (array_slice($edges, 0, 50) as $edge) {
                $freed = $this->simulateEdgeRemoval($clusterAddrs, $edge);
                if ($freed > $bestFreed) {
                    $bestFreed = $freed;
                    $bestBreak = $edge;
                }
            }
        }

        if ($bestBreak !== null) {
            $bestBreak['freed_estimate'] = $bestFreed;
        }

        return $bestBreak;
    }

    /**
     * Simulate removing an edge and compute how much memory would become freeable.
     *
     * @param string[] $clusterAddrs
     * @param array{source: string, property: string, target: string} $edge
     */
    private function simulateEdgeRemoval(array $clusterAddrs, array $edge): int
    {
        $clusterSet = array_flip($clusterAddrs);

        // Build adjacency within cluster, minus the removed edge
        $adj = [];
        $reverseAdj = [];
        foreach ($clusterAddrs as $addr) {
            $adj[$addr] = [];
            $reverseAdj[$addr] = [];
        }

        foreach ($clusterAddrs as $addr) {
            foreach ($this->getChildren($addr) as $prop => $childAddr) {
                if (!isset($clusterSet[$childAddr])) {
                    continue;
                }
                // Skip the removed edge
                if ($addr === $edge['source'] && $childAddr === $edge['target'] && (string)$prop === $edge['property']) {
                    continue;
                }
                $adj[$addr][] = $childAddr;
                $reverseAdj[$childAddr][] = $addr;
            }
        }

        // Find items that have no remaining intra-cluster incoming edges
        // (they become "free" — no longer held by the cycle)
        $freedAddrs = [];
        $queue = [];

        foreach ($clusterAddrs as $addr) {
            if (empty($reverseAdj[$addr])) {
                $queue[] = $addr;
            }
        }

        // Propagate: removing a freed node may free its successors
        for ($qi = 0; $qi < count($queue); $qi++) {
            $current = $queue[$qi];
            $freedAddrs[$current] = true;

            foreach ($adj[$current] as $next) {
                if (isset($freedAddrs[$next])) {
                    continue;
                }
                // Remove $current from next's reverse adj
                $reverseAdj[$next] = array_values(array_filter(
                    $reverseAdj[$next],
                    fn(string $a) => $a !== $current
                ));
                if (empty($reverseAdj[$next])) {
                    $queue[] = $next;
                }
            }
        }

        $freedSize = 0;
        foreach ($freedAddrs as $addr => $_) {
            $freedSize += $this->getShallowSize($addr);
        }

        return $freedSize;
    }

    /**
     * Get class summary: count and total size grouped by class name.
     *
     * @param string[]|null $filterAddrs If provided, only summarise these addresses
     * @return array<string, array{count: int, size: int}>
     */
    public function getClassSummary(?array $filterAddrs = null): array
    {
        $summary = [];
        $addresses = $filterAddrs ?? array_keys($this->items);

        foreach ($addresses as $addr) {
            $item = $this->items[$addr] ?? null;
            if ($item === null) {
                continue;
            }

            $label = ($item['type'] ?? '') === 'object'
                ? ($item['class'] ?? '(anonymous)')
                : ($item['type'] ?? 'unknown');

            if (!isset($summary[$label])) {
                $summary[$label] = ['count' => 0, 'size' => 0];
            }
            $summary[$label]['count']++;
            $summary[$label]['size'] += (int)($item['size'] ?? 0);
        }

        // Sort by total size descending
        uasort($summary, fn(array $a, array $b) => $b['size'] <=> $a['size']);

        return $summary;
    }

    /**
     * Find the reference path from any root to a given address.
     * Returns array of [address, property] pairs forming the path,
     * or empty if the item is orphaned.
     *
     * @return array<array{address: string, property: string}>
     */
    public function findReferencePath(string $targetAddr): array
    {
        if (!isset($this->items[$targetAddr])) {
            return [];
        }

        // BFS backwards from target to a root
        $visited = [$targetAddr => true];
        $parentMap = []; // child => ['parent' => addr, 'property' => name]
        $queue = [$targetAddr];

        for ($qi = 0; $qi < count($queue); $qi++) {
            $current = $queue[$qi];

            if ($this->isRoot($current)) {
                // Reconstruct path from root to target
                $path = [];
                $node = $current;
                while ($node !== $targetAddr) {
                    // Find which child edge leads toward target
                    $found = false;
                    foreach ($this->getChildren($node) as $prop => $child) {
                        if ($child === $targetAddr || isset($parentMap[$child])) {
                            $path[] = ['address' => $node, 'property' => (string)$prop];
                            $node = $child;
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        break;
                    }
                }

                return $path;
            }

            foreach ($this->getParents($current) as $parentAddr) {
                if (!isset($visited[$parentAddr]) && isset($this->items[$parentAddr])) {
                    $visited[$parentAddr] = true;
                    $parentMap[$current] = $parentAddr;
                    $queue[] = $parentAddr;
                }
            }
        }

        return []; // Orphaned - no path from root
    }

    /**
     * Reverse post-order traversal for topological sorting.
     *
     * @return string[]
     */
    private function reversePostOrder(): array
    {
        $visited = [];
        $order = [];

        foreach ($this->items as $addr => $_) {
            if (!isset($visited[$addr])) {
                $this->postOrderDfs($addr, $visited, $order);
            }
        }

        return $order; // Already in reverse post-order (leaves first)
    }

    private function postOrderDfs(string $addr, array &$visited, array &$order): void
    {
        // Iterative DFS to avoid stack overflow on large graphs
        $stack = [[$addr, false]];
        $visited[$addr] = true;

        while (!empty($stack)) {
            [$current, $processed] = array_pop($stack);

            if ($processed) {
                $order[] = $current;
                continue;
            }

            // Re-push with processed flag
            $stack[] = [$current, true];

            foreach ($this->getChildren($current) as $childAddr) {
                if (!isset($visited[$childAddr]) && isset($this->items[$childAddr])) {
                    $visited[$childAddr] = true;
                    $stack[] = [$childAddr, false];
                }
            }
        }
    }

    /**
     * Format bytes into human-readable string.
     */
    public static function formatBytes(int|string $bytes): string
    {
        $bytes = (int) $bytes;
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
