<?php

namespace App\Izvestai;

/**
 * Опис на извештај: наслов и делови (табели). Ист опис одат екранот (JSON),
 * печатот (HTML) и Excel — затоа трите не може да се разликуваат.
 *
 * Колона: [клуч, натпис, вид] — text | date | money | int | pct.
 * Ред: низа по клуч; `_b` = задебелен (подзбир, наслов на група).
 */
final class Opis
{
    public array $delovi = [];

    public array $potpisi = [];

    public array $zabeleski = [];

    public bool $polozen = false;

    public function __construct(public string $naslov, public string $podnaslov = '')
    {
    }

    /** @param list<array{0: string, 1: string, 2?: string}> $koloni */
    public function del(array $koloni, array $redovi, ?array $zbir = null, ?string $naslov = null, array $tekst = [], bool $novaStrana = false, array $potpisi = []): self
    {
        $this->delovi[] = [
            'title' => $naslov, 'text' => $tekst, 'columns' => array_map(fn ($k) => ['key' => $k[0], 'text' => $k[1], 'type' => $k[2] ?? 'text'], $koloni),
            'rows' => array_values($redovi), 'totals' => $zbir, 'page_break' => $novaStrana, 'signatures' => $potpisi,
        ];
        $this->polozen = $this->polozen || count($koloni) > 8;

        return $this;
    }

    /** Табела со два столба: натпис — вредност. */
    public function podatoci(array $parovi, ?string $naslov = null, bool $novaStrana = false, array $tekst = [], array $potpisi = []): self
    {
        $r = [];
        foreach ($parovi as $k => $v) {
            $r[] = ['k' => $k, 'v' => is_int($v) || is_float($v) ? number_format($v, 2, ',', '.') : $v];
        }

        return $this->del([['k', '', 'text'], ['v', '', 'right']], $r, null, $naslov, $tekst, $novaStrana, $potpisi);
    }

    public function zabeleska(string $t): self
    {
        $this->zabeleski[] = $t;

        return $this;
    }

    public function potpisi(string ...$p): self
    {
        $this->potpisi = $p;

        return $this;
    }

    public function json(): array
    {
        return ['title' => $this->naslov, 'subtitle' => $this->podnaslov, 'sections' => $this->delovi, 'signatures' => $this->potpisi, 'notes' => $this->zabeleski, 'landscape' => $this->polozen];
    }

    /** Повеќе делови одат еден под друг во ист лист. */
    public function xlsx(array $meta): array
    {
        $rows = $bold = [];
        $eden = count($this->delovi) === 1;
        $head = $eden ? array_column($this->delovi[0]['columns'], 'text') : [];
        $kel = fn ($v, $t) => $v === null ? null : ($t === 'date' ? ($v ? date('d.m.Y', strtotime($v)) : null) : (in_array($t, ['money', 'pct', 'int'], true) && is_numeric($v) ? (float) $v : $v));
        foreach ($this->delovi as $d) {
            if (! $eden) {
                if ($d['title']) {
                    $bold[] = count($rows);
                    $rows[] = [$d['title']];
                }
                foreach ($d['text'] as $t) {
                    $rows[] = [$t];
                }
                $bold[] = count($rows);
                $rows[] = array_column($d['columns'], 'text');
            }
            foreach ($d['rows'] as $r) {
                if (! empty($r['_b'])) {
                    $bold[] = count($rows);
                }
                $rows[] = array_map(fn ($k) => $kel($r[$k['key']] ?? null, $k['type']), $d['columns']);
            }
            if ($d['totals']) {
                $bold[] = count($rows);
                $rows[] = array_map(fn ($k) => $kel($d['totals'][$k['key']] ?? null, $k['type']), $d['columns']);
            }
            if (! $eden) {
                $rows[] = [];
            }
        }

        return ['title' => $this->naslov, 'meta' => $meta + ($this->podnaslov ? ['Опис' => $this->podnaslov] : []), 'head' => $head, 'rows' => $rows, 'bold' => $bold];
    }
}
