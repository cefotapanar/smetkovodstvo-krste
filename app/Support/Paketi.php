<?php

namespace App\Support;

use App\Exceptions\PaketGreska;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Пакетите за ажурирање на Windows програмата — на серверот, НЕ во git (истото
 * правило како кај ЕРП-от: git не заборава, а секоја верзија е ~20 MB).
 *
 * `lokalna-app/build.py` го качува пакетот по делови, серверот ги чува
 * последните три. Се служи најновиот качен што НЕ е понов од `local_app` во
 * config/version.php — новата програма знае да бара рути што стариот код ги
 * нема, па пакетот оживува дури кога ќе стигне и кодот што го најавува.
 */
final class Paketi
{
    /** Колку верзии стојат на серверот (плус живата, ако е постара од нив). */
    public const ZADRZHI = 3;

    public const MANIFEST = 'verzija.json';

    public const APLIKACII = ['smetkovodstvo'];

    /** Најголем дел по барање: со резерва за граница од 2 MB по барање. */
    public const NAJGOLEM_DEL = 1_572_864;

    public const NAJGOLEM_PAKET = 200 * 1_048_576;

    private const PRIMA = '.prima-';

    private const STARO = '.staro-';

    private function __construct(
        public readonly string $app,
        public readonly string $zip,
        private readonly string $stara,
        private readonly ?string $najava,
    ) {}

    public static function za(string $app): self
    {
        return match ($app) {
            'smetkovodstvo' => new self('smetkovodstvo', 'SmetkovodstvoKrste.zip',
                base_path('lokalna-app/paket'), ((string) config('version.local_app')) ?: null),
            default => throw new InvalidArgumentException("Непозната апликација: {$app}"),
        };
    }

    public function papka(): string
    {
        return rtrim((string) config('paketi.koren', storage_path('paketi')), '/\\').'/'.$this->app;
    }

    public static function vazhechka(string $verzija): bool
    {
        return (bool) preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/', $verzija);
    }

    /** @return list<string> качените ЦЕЛОСНИ верзии, најновата прва */
    public function verzii(): array
    {
        $out = [];
        foreach (@scandir($this->papka()) ?: [] as $ime) {
            $d = $this->papka().'/'.$ime;
            if (self::vazhechka($ime) && is_file($d.'/'.self::MANIFEST) && is_file($d.'/'.$this->zip)) {
                $out[] = $ime;
            }
        }
        usort($out, fn ($a, $b) => version_compare($b, $a));

        return $out;
    }

    /** Папката од која се служи сега; null = пакет нема никаде. */
    public function zhiva(): ?string
    {
        foreach ($this->verzii() as $v) {
            if ($this->najava === null || version_compare($v, $this->najava, '<=')) {
                return $this->papka().'/'.$v;
            }
        }

        return is_file($this->stara.'/'.$this->zip) && is_file($this->stara.'/'.self::MANIFEST)
            ? $this->stara : null;
    }

    /** @return array<string, mixed>|null */
    public function manifest(?string $papka): ?array
    {
        if ($papka === null || ! is_file($papka.'/'.self::MANIFEST)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($papka.'/'.self::MANIFEST), true);

        return is_array($data) ? $data : null;
    }

    /** За `build.py`: што стои, што се служи и зошто. */
    public function stanje(): array
    {
        $zhiva = $this->zhiva();

        return [
            'zhiva' => $zhiva === null ? null : (string) ($this->manifest($zhiva)['verzija'] ?? ''),
            'od_kod' => $zhiva !== null && $zhiva === $this->stara,   // старата папка во кодот, не качен
            'najava' => $this->najava,
            'verzii' => array_map(fn ($v) => [
                'verzija' => $v,
                'golemina' => filesize($this->papka().'/'.$v.'/'.$this->zip),
                'datum' => (string) ($this->manifest($this->papka().'/'.$v)['datum'] ?? ''),
            ], $this->verzii()),
        ];
    }

    /* ─────────────────────────────── качување ─────────────────────────────── */

    /** @param array<string, mixed> $manifest */
    public function pochni(string $verzija, string $sha256, int $golemina, array $manifest): void
    {
        $sha256 = strtolower($sha256);
        if (! self::vazhechka($verzija)) {
            throw new PaketGreska("Неважечка верзија „{$verzija}“.");
        }
        if (! preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw new PaketGreska('Неважечки sha256.');
        }
        if ($golemina < 1 || $golemina > self::NAJGOLEM_PAKET) {
            throw new PaketGreska('Неважечка големина на пакетот.');
        }
        // Манифестот е тоа што апликацијата ќе го чита — мора да зборува за ОВОЈ zip.
        if ((string) ($manifest['verzija'] ?? '') !== $verzija
            || strtolower((string) ($manifest['sha256'] ?? '')) !== $sha256) {
            throw new PaketGreska('verzija.json не одговара на пакетот (верзија или sha256).');
        }

        $dir = $this->papka().'/'.self::PRIMA.$verzija;
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        file_put_contents($dir.'/'.self::MANIFEST,
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");
        file_put_contents($dir.'/ocekuvano.json', json_encode(['sha256' => $sha256, 'golemina' => $golemina]));
        file_put_contents($dir.'/'.$this->zip.'.del', '');
    }

    /**
     * Дел од пакетот на место `$od`. Повторен дел (пад на врската по пратено)
     * ја сече датотеката на `$od` и пишува одново — затоа повторувањето е безбедно.
     */
    public function del(string $verzija, int $od, string $bajti): int
    {
        [$dir, $ocek] = $this->pochnato($verzija);
        $f = $dir.'/'.$this->zip.'.del';
        $n = strlen($bajti);
        if ($n === 0 || $n > self::NAJGOLEM_DEL) {
            throw new PaketGreska('Делот е празен или преголем.');
        }
        clearstatcache(true, $f);
        $ima = (int) filesize($f);
        if ($od < 0 || $od > $ima) {
            throw new PaketGreska("Фали дел: серверот има {$ima} бајти, а делот почнува на {$od}.");
        }
        if ($od + $n > $ocek['golemina']) {
            throw new PaketGreska('Делот излегува над најавената големина.');
        }

        $h = fopen($f, 'c+b');
        flock($h, LOCK_EX);
        ftruncate($h, $od);
        fseek($h, $od);
        fwrite($h, $bajti);
        fflush($h);
        flock($h, LOCK_UN);
        fclose($h);

        return $od + $n;
    }

    /** @return array{zhiva: ?string, verzii: list<string>, izbrishani: list<string>} */
    public function zavrshi(string $verzija): array
    {
        [$dir, $ocek] = $this->pochnato($verzija);
        $f = $dir.'/'.$this->zip.'.del';
        clearstatcache(true, $f);
        if ((int) filesize($f) !== (int) $ocek['golemina']) {
            throw new PaketGreska('Пакетот не стигнал цел: '.filesize($f).' од '.$ocek['golemina'].' бајти.');
        }
        if (! hash_equals((string) $ocek['sha256'], hash_file('sha256', $f))) {
            throw new PaketGreska('sha256 не одговара — пакетот е расипан при качувањето. Пушти пак.');
        }
        rename($f, $dir.'/'.$this->zip);
        @unlink($dir.'/ocekuvano.json');

        // Папката станува „верзија“ со едно преименување: полупакет никогаш не се служи.
        $cel = $this->papka().'/'.$verzija;
        if (is_dir($cel)) {
            $staro = $this->papka().'/'.self::STARO.$verzija.'-'.getmypid();
            rename($cel, $staro);
            rename($dir, $cel);
            File::deleteDirectory($staro);
        } else {
            rename($dir, $cel);
        }

        $izbrishani = $this->chisti();
        $stanje = $this->stanje();

        return ['zhiva' => $stanje['zhiva'], 'verzii' => $this->verzii(), 'izbrishani' => $izbrishani];
    }

    /**
     * Ги остава најновите ZADRZHI и живата (ако е постара од нив — пр. качени
     * се три понови, а кодот што ги најавува уште не е повлечен). Напуштените
     * качувања (прекинат build.py) се бришат по еден ден.
     *
     * @return list<string> избришаните верзии
     */
    public function chisti(): array
    {
        $zhiva = $this->zhiva();
        $chuvaj = array_slice($this->verzii(), 0, self::ZADRZHI);
        $izbrishani = [];
        foreach ($this->verzii() as $v) {
            $p = $this->papka().'/'.$v;
            if (in_array($v, $chuvaj, true) || $p === $zhiva) {
                continue;
            }
            File::deleteDirectory($p);
            $izbrishani[] = $v;
        }
        foreach (@scandir($this->papka()) ?: [] as $ime) {
            $p = $this->papka().'/'.$ime;
            if ((str_starts_with($ime, self::PRIMA) || str_starts_with($ime, self::STARO))
                && is_dir($p) && filemtime($p) < time() - 86400) {
                File::deleteDirectory($p);
            }
        }

        return $izbrishani;
    }

    /** @return array{0: string, 1: array{sha256: string, golemina: int}} */
    private function pochnato(string $verzija): array
    {
        if (! self::vazhechka($verzija)) {
            throw new PaketGreska("Неважечка верзија „{$verzija}“.");
        }
        $dir = $this->papka().'/'.self::PRIMA.$verzija;
        $ocek = is_file($dir.'/ocekuvano.json')
            ? json_decode((string) file_get_contents($dir.'/ocekuvano.json'), true) : null;
        if (! is_array($ocek) || ! is_file($dir.'/'.$this->zip.'.del')) {
            throw new PaketGreska('Качувањето на оваа верзија не е почнато (прво pochni).');
        }

        return [$dir, ['sha256' => (string) $ocek['sha256'], 'golemina' => (int) $ocek['golemina']]];
    }
}
