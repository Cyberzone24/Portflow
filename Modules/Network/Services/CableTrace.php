<?php

namespace Modules\Network\Services;

use Modules\Network\Models\Connection;

/**
 * Kabelverfolgung (DEV includes/core/cable_trace.php): Ab einem Port über Durchreichen
 * (Patchpanel, Dose, Kupplung) bis zum Endpunkt; max. Hops, Zyklenschutz, Ist vor Soll.
 */
class CableTrace
{
    public function __construct(private NetworkGraph $graph, private bool $preferExpected = true, private ?int $maxHops = null)
    {
        $this->maxHops ??= (int) config('network.trace_max_hops', 16);
    }

    /**
     * @param  'both'|'forward'|'backward'  $direction
     * @return array{start: array, branches: list<list<array>>, notes: list<string>}
     */
    public function fromPort(string $portId, string $direction = 'both'): array
    {
        $start = $this->graph->port($portId);
        if (! $start) {
            return ['start' => null, 'branches' => [], 'notes' => [__('Port nicht gefunden')]];
        }
        $branches = [];
        foreach ($this->graph->connectionsOf($portId, $this->preferExpected) as $connection) {
            [$a, $b] = $connection->ends($this->preferExpected);
            if (($direction === 'forward' && $a !== $portId) || ($direction === 'backward' && $b !== $portId)) {
                continue;
            }
            $other = $connection->otherEnd($portId, $this->preferExpected);
            $branches[] = $other ? $this->walk($connection, $other, $portId) : [['cable' => NetworkGraph::connectionEdge($connection), 'port' => null, 'stop' => 'dangling_cable']];
        }

        return [
            'start' => $this->graph->portNode($start),
            'branches' => $branches,
            'notes' => $branches ? [] : [__('Port hat keine Verbindungen')],
        ];
    }

    /** Ein Ast: Liste von Hops [cable, port, endpoint?, stop?] */
    public function walk(Connection $via, string $arrivedAt, ?string $from = null): array
    {
        $hops = [];
        $visitedConnections = [$via->id => true];
        $visitedPorts = $from ? [$from => true] : [];
        $currentId = $arrivedAt;
        $hops[] = $this->hop($via, $currentId);

        for ($i = 0; $i < $this->maxHops; $i++) {
            $current = $this->graph->port($currentId);
            if (! $current) {
                $hops[array_key_last($hops)]['stop'] = 'unresolved';
                break;
            }
            if (isset($visitedPorts[$currentId])) {
                $hops[array_key_last($hops)]['stop'] = 'cycle';
                break;
            }
            $visitedPorts[$currentId] = true;
            if (! $this->graph->isPassthrough($current)) {
                $hops[array_key_last($hops)]['endpoint'] = true;
                break;
            }
            $next = null;
            foreach ($this->graph->connectionsOf($currentId, $this->preferExpected) as $candidate) {
                if (! isset($visitedConnections[$candidate->id])) {
                    $next = $candidate;
                    break;
                }
            }
            if (! $next) {
                $hops[array_key_last($hops)]['stop'] = 'dead_end';
                break;
            }
            $visitedConnections[$next->id] = true;
            $other = $next->otherEnd($currentId, $this->preferExpected);
            if (! $other) {
                $hops[] = ['cable' => NetworkGraph::connectionEdge($next), 'port' => null, 'stop' => 'dangling_cable'];
                break;
            }
            $hops[] = $this->hop($next, $other);
            $currentId = $other;
        }
        $last = array_key_last($hops);
        if (count($hops) > $this->maxHops && empty($hops[$last]['endpoint'])) {
            $hops[$last]['stop'] ??= 'max_hops';
        }

        return $hops;
    }

    private function hop(Connection $c, string $portId): array
    {
        $port = $this->graph->port($portId);

        return ['cable' => NetworkGraph::connectionEdge($c), 'port' => $port ? $this->graph->portNode($port) : null];
    }

    /** Endpunkt eines Asts (letzter Port, falls kein Durchreiche-Abbruch) */
    public static function endpoint(array $branch): ?array
    {
        $last = end($branch);

        return ($last && ! empty($last['endpoint'])) ? $last['port'] : null;
    }
}
