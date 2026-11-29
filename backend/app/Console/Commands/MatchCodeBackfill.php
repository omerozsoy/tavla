<?php

namespace App\Console\Commands;

use App\Models\Commission;
use App\Models\MatchMove;
use App\Models\MatchResult;
use App\Models\Room;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gecmis HARF oda kodlarini benzersiz 6-haneli sayisal koda cevirir.
 *
 * Kok neden: rooms.code 5 harfliydi ve budanan oda kodu serbest kalip YENIDEN kullaniliyordu
 * -> ayni kod birden fazla maca isaret ediyordu (MCX6B: 2 mac). match_results/match_moves/
 * commissions hep koda bagli oldugundan panel/analiz "baska mac" gosteriyordu.
 *
 * Her mac TEK transaction'da donusur (rooms + match_results + match_moves + commissions kilit
 * adimda). Idempotent: zaten /^\d{6}$/ olan kodlar atlanir -> yeniden calistirma devam eder.
 * HARIC: null/'' kod, 6-haneli sayisal, 'T'+id (turnuva komisyonu, gercek oda degil), AKTIF
 * (finished olmayan) oda kodu (istemci kodu elinde tutar, desync olmasin).
 */
class MatchCodeBackfill extends Command
{
    protected $signature = 'tavla:matchcode-backfill {--dry : Yalniz say/raporla, yazma}';

    protected $description = 'Gecmis harf oda kodlarini benzersiz 6-haneli sayisal koda cevirir (atomik, idempotent).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');

        $codes = MatchResult::query()
            ->whereNotNull('room_code')->where('room_code', '!=', '')
            ->distinct()->pluck('room_code')
            ->filter(fn ($c) => ! preg_match('/^\d{6}$/', (string) $c) && ! str_starts_with((string) $c, 'T'))
            ->values();

        $renamed = 0;
        $groups = 0;
        $skipped = 0;

        foreach ($codes as $old) {
            // Aktif oda (finished degil) kodu dokunulmaz.
            if (Room::where('code', $old)->where('status', '!=', 'finished')->exists()) {
                $skipped++;

                continue;
            }

            $clusters = $this->cluster(
                MatchResult::where('room_code', $old)->orderBy('created_at')->orderBy('id')->get(['id', 'created_at'])
            );
            // match_moves: room_id KESIN mac kimligi; min(created_at) ile kronolojik sirala.
            $moveRoomIds = MatchMove::where('room_code', $old)
                ->select('room_id', DB::raw('MIN(created_at) as t'))
                ->groupBy('room_id')->orderBy('t')->pluck('room_id')->all();

            if ($dry) {
                $groups += max(count($clusters), count($moveRoomIds), 1);
                $renamed++;

                continue;
            }

            DB::transaction(function () use ($old, $clusters, $moveRoomIds, &$groups) {
                $codesByIndex = [];
                $n = max(count($clusters), count($moveRoomIds));
                for ($i = 0; $i < $n; $i++) {
                    $new = Room::newCode();
                    $codesByIndex[$i] = $new;
                    if (isset($clusters[$i])) {
                        MatchResult::whereIn('id', $clusters[$i]['ids'])->update(['room_code' => $new]);
                    }
                    if (isset($moveRoomIds[$i])) {
                        MatchMove::where('room_code', $old)->where('room_id', $moveRoomIds[$i])->update(['room_code' => $new]);
                        Room::where('id', $moveRoomIds[$i])->where('code', $old)->update(['code' => $new]);
                    }
                    $groups++;
                }
                // match_moves'u olmayan (eski) maclarda oda hala eski kodda -> ilk kodu uygula.
                if (! empty($codesByIndex)) {
                    Room::where('code', $old)->where('status', 'finished')->update(['code' => $codesByIndex[0]]);
                }
                // commissions: en yakin kumenin kodu (created_at); kume yoksa ilk kod.
                foreach (Commission::where('room_code', $old)->get(['id', 'created_at']) as $c) {
                    $idx = $this->nearestClusterIndex($clusters, $c->created_at);
                    Commission::where('id', $c->id)->update(['room_code' => $codesByIndex[$idx] ?? $codesByIndex[0]]);
                }
            });
            $renamed++;
        }

        $this->info(($dry ? '[DRY] ' : '')."Donusturulen kod: {$renamed}, mac grubu: {$groups}, atlanan(aktif): {$skipped}");

        return self::SUCCESS;
    }

    /** match_results satirlarini created_at bosluguna (>120dk) gore ayri maclara kumele. */
    private function cluster($rows): array
    {
        $clusters = [];
        $cur = null;
        $lastT = null;
        foreach ($rows as $r) {
            $t = $r->created_at ? Carbon::parse($r->created_at) : null;
            if ($cur === null || ($t && $lastT && abs($t->diffInMinutes($lastT)) > 120)) {
                if ($cur !== null) {
                    $clusters[] = $cur;
                }
                $cur = ['ids' => [], 'anchor' => $t];
            }
            $cur['ids'][] = $r->id;
            if ($t) {
                $lastT = $t;
            }
        }
        if ($cur !== null) {
            $clusters[] = $cur;
        }

        return $clusters;
    }

    private function nearestClusterIndex(array $clusters, $createdAt): int
    {
        $t = $createdAt ? Carbon::parse($createdAt) : null;
        if (empty($clusters) || ! $t) {
            return 0;
        }
        $best = 0;
        $bestD = PHP_INT_MAX;
        foreach ($clusters as $i => $c) {
            if (! $c['anchor']) {
                continue;
            }
            $d = abs($t->diffInSeconds($c['anchor'], false));
            if ($d < $bestD) {
                $bestD = $d;
                $best = $i;
            }
        }

        return $best;
    }
}
