<?php

namespace App\Support;

/**
 * Парсер за банкарски изводи во MT940 (SWIFT) формат — како што ги
 * извезува НЛБ (DpsStatement*.txt).
 *
 * Една датотека = една или повеќе пораки {1:...}{2:...}{4: ... }.
 * Враќа структуриран список на изводи со ставки, без никаква логика
 * за поврзување (тоа се прави погоре, во контролерот/прегледот).
 */
class Mt940Parser
{
    /** @return array<int, array> список изводи */
    public function parse(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", trim($raw));
        // Раздели на пораки (секоја почнува со {1:).
        $messages = preg_split('/(?=\{1:)/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $statements = [];
        foreach ($messages as $msg) {
            $st = $this->parseMessage($msg);
            if ($st) {
                $st['raw'] = $msg;
                $statements[] = $st;
            }
        }

        return $statements;
    }

    private function parseMessage(string $msg): ?array
    {
        $pos = strpos($msg, '{4:');
        if ($pos === false) {
            return null;
        }
        $body = substr($msg, $pos + 3);
        // Тргни го завршниот } (или -}) на блокот 4.
        $body = preg_replace('/-?\}\s*$/', '', $body);

        // Спои продолжени линии: линија што не почнува со :NN: е продолжение.
        $tags = [];
        $cur = null;
        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/', $line, $m)) {
                if ($cur) {
                    $tags[] = $cur;
                }
                $cur = [$m[1], $m[2]];
            } elseif ($cur) {
                $cur[1] .= $line; // продолжение — без нов ред
            }
        }
        if ($cur) {
            $tags[] = $cur;
        }

        $st = [
            'ref' => null, 'izvod_broj' => null, 'account' => null, 'currency' => null,
            'date' => null, 'opening' => null, 'closing' => null,
            'entries' => [],
        ];

        foreach ($tags as [$tag, $val]) {
            switch ($tag) {
                case '20':
                    $st['ref'] = trim($val);
                    break;
                case '25':
                    // Од 09.11.2026 може да дојде како IBAN (MK07 + 15 цифри) — `Smetka`.
                    $st['account'] = Smetka::domashna($val);
                    break;
                case '28C':
                    $st['izvod_broj'] = self::broj($val);
                    break;
                case '60F':
                case '60M':
                    $b = $this->parseBalance($val);
                    $st['opening'] = $b['amount'];
                    $st['date'] = $st['date'] ?? $b['date'];
                    $st['currency'] = $b['currency'];
                    break;
                case '62F':
                case '62M':
                    $st['closing'] = $this->parseBalance($val)['amount'];
                    break;
                case '61':
                    $st['entries'][] = $this->parseEntry($val);
                    break;
                case '86':
                    if ($st['entries']) {
                        $last = array_key_last($st['entries']);
                        $st['entries'][$last] = array_merge($st['entries'][$last], $this->parseInfo($val));
                    }
                    break;
            }
        }

        // Исфрли празни/невалидни ставки.
        $st['entries'] = array_values(array_filter($st['entries'], fn ($e) => $e !== null));

        return $st['izvod_broj'] ? $st : null;
    }

    /** :60F:C260618MKD235952,00 → ['dc'=>'C','date'=>'2026-06-18','amount'=>235952.00] */
    private function parseBalance(string $v): array
    {
        if (preg_match('/^([DC])(\d{6})([A-Z]{3})([\d.,]+)/', trim($v), $m)) {
            return [
                'dc' => $m[1],
                'date' => $this->date6($m[2]),
                'currency' => $m[3],
                'amount' => $this->amount($m[4]),
            ];
        }

        return ['dc' => null, 'date' => null, 'currency' => null, 'amount' => null];
    }

    /** „005“ → „5“; на девизната сметка „028/1“ → „28“ (по косата црта е редниот број на страната). */
    public static function broj(string $v): string
    {
        $v = trim($v);

        return ltrim(preg_replace('~/0*1$~', '', $v), '0') ?: $v;
    }

    /**
     * :61:2606180618D7635,00NMSC210054582930117//26-3000-04312
     *
     * Девизната: :61:261221DR280,00NTRF2026028/978/…//… — по D/C стои уште една буква (трета од валутата: EUR → R,
     * MKD → D), а пред „//“ е број на налог, не сметка. ⚠ „DR“/„CR“ НЕ се сторна; сторно е „RD“/„RC“.
     */
    private function parseEntry(string $v): ?array
    {
        if (! preg_match('/^(\d{6})(\d{4})?(RC|RD|[DC])[A-Z]?([\d.,]+)N[A-Z]{3}(.*?)\/\/(.*)$/u', trim($v), $m)) {
            return null;
        }
        $dc = $m[3];
        $isCredit = ($dc === 'C' || $dc === 'RD');

        return [
            'date' => $this->date6($m[1]),
            'dc' => $isCredit ? 'C' : 'D',
            'amount' => $this->amount($m[4]),
            'cp_account' => str_contains($m[5], '/') ? null : (Smetka::domashna($m[5]) ?: null),
            'bank_ref' => trim($m[6]) ?: null,
            'cp_name' => null,
            'purpose' => null,
            'code' => null,
        ];
    }

    /**
     * :86:/BENM|ORDP/<acct>/BNAME/<name>/PRPD/<purpose>/CODE/<code>
     *
     * ⚠ Од 09.11.2026 (ISO 20022): сметката може да е IBAN (MK07…), а шифрата —
     * четири букви (GDDS, CASH…) наместо три цифри. Старите изводи даваат ИСТО:
     * таму сметката е само цифри, а шифрата е последна во полето.
     */
    private function parseInfo(string $v): array
    {
        $out = [];
        if (preg_match('#/(?:BENM|ORDP)/((?:MK\d{2})?\d+)#i', $v, $m)) {
            $out['cp_account'] = Smetka::domashna($m[1]);
        }
        if (preg_match('#/BNAME/(.*?)(?=/PRPD/|/CODE/|$)#u', $v, $m)) {
            $out['cp_name'] = trim($m[1]);
        }
        if (preg_match('#/PRPD/(.*?)(?=/CODE/|$)#u', $v, $m)) {
            $out['purpose'] = trim($m[1]);
        }
        if (preg_match('#/CODE/([0-9A-Za-z]+)#', $v, $m)) {
            $out['code'] = strtoupper($m[1]);
        }

        return $out;
    }

    private function date6(string $yymmdd): string
    {
        $y = (int) substr($yymmdd, 0, 2);
        $mo = substr($yymmdd, 2, 2);
        $d = substr($yymmdd, 4, 2);

        return sprintf('20%02d-%s-%s', $y, $mo, $d);
    }

    private function amount(string $a): float
    {
        // MK формат: 7.635,00 или 7635,00 → 7635.00
        $a = str_replace('.', '', $a);
        $a = str_replace(',', '.', $a);

        return (float) $a;
    }
}
