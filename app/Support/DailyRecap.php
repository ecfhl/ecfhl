<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class DailyRecap
{
    private const NHL = 'https://api-web.nhle.com/v1';
    private const RECAP_CACHE = 'daily-recap:latest:v1';
    private const SCORES_CACHE = 'daily-recap-scores:latest:v1';

    public function __construct(private readonly FantasyDay $day) {}

    public static function fantraxPlayers(?string $date = null): string
    {
        $base = 'https://www.fantrax.com/fantasy/league/092zcn40molvao69/players';
        if ($date === null) return $base;
        $date = rawurlencode($date);
        return $base.';statusOrTeamFilter=ALL;pageNumber=1;datePlaying=ALL;startDate='.$date.';endDate='.$date.';timeframeTypeCode=BY_DATE';
    }

    private function cachedDay(string $key, string $date): ?array
    {
        if ($date !== $this->day->today()->subDay()->toDateString()) return null;
        $entry = Cache::store('file')->get($key);
        return ($entry['date'] ?? null) === $date ? $entry['result'] : null;
    }

    private function cacheDay(string $key, string $date, array $result, int $seconds): void
    {
        $now = \Carbon\CarbonImmutable::now(FantasyDay::TIMEZONE);
        $today = $this->day->today($now);
        if ($date !== $today->subDay()->toDateString()) return;
        $seconds = min($seconds, $today->addDay()->timestamp - $now->timestamp);
        Cache::store('file')->put($key, compact('date', 'result'), $seconds);
    }

    public function forDate(string $date): array
    {
        $key = self::RECAP_CACHE;
        if ($date !== $this->day->today()->subDay()->toDateString()) return $this->unavailable();
        $cache = Cache::store('file');
        if ($cached = $this->cachedDay($key, $date)) return $cached;

        // Cache compact results, not the underlying play-by-play or box scores.
        // Concurrent cold requests never fan out to NHL independently.
        try {
            return $cache->lock($key.':lock', 45)->get(function () use ($date, $key) {
                if ($cached = $this->cachedDay($key, $date)) return $cached;
                try {
                    $data = Http::connectTimeout(8)->timeout(12)->get(self::NHL.'/score/'.$date)->throw()->json();
                    if (!is_array($data['games'] ?? null)) throw new \RuntimeException('Missing NHL scores.');
                } catch (\Throwable $e) {
                    report($e);
                    $result = $this->unavailable();
                    $this->cacheDay($key, $date, $result, 30);
                    return $result;
                }
                $details = [];
                $finals = array_filter($data['games'], fn($game) => self::final($game) && ctype_digit((string)($game['id'] ?? '')));
                foreach (array_chunk($finals, 8) as $batch) {
                    $responses = Http::pool(function (Pool $pool) use ($batch) {
                        $requests = [];
                        foreach ($batch as $game) {
                            $id = (string)$game['id'];
                            foreach (['boxscore', 'play-by-play'] as $kind) {
                                $requests[] = $pool->as($id.'-'.$kind)->connectTimeout(8)->timeout(12)
                                    ->get(self::NHL.'/gamecenter/'.$id.'/'.$kind);
                            }
                        }
                        return $requests;
                    }, 0);
                    foreach ($batch as $game) {
                        $id = $game['id'];
                        foreach (['boxscore', 'play-by-play'] as $kind) {
                            $response = $responses[$id.'-'.$kind] ?? null;
                            if ($response instanceof Response && $response->successful()) {
                                $details[$id][$kind] = $response->json();
                            }
                        }
                    }
                }
                $result = self::build($data['games'], $details);
                $this->cacheDay($key, $date, $result, $result['partial'] || $result['pending'] || !$result['games'] ? 90 : 21600);
                return $result;
            }) ?: $this->unavailable();
        } catch (\Throwable $e) {
            report($e);
            return $this->unavailable();
        }
    }

    /** Home can show the latest supported slate without waiting for an upstream request. */
    public function cachedScores(string $date): ?array
    {
        $recap = $this->cachedDay(self::RECAP_CACHE, $date);
        if ($recap && !$recap['unavailable']) {
            $games = array_map(fn($game) => array_intersect_key($game, array_flip(['id', 'away', 'home', 'outcome'])), $recap['games']);
            return ['games'=>$games, 'pending'=>$recap['pending'], 'unavailable'=>false];
        }
        return $this->cachedDay(self::SCORES_CACHE, $date);
    }

    /** Fetch the scoreboard only; Home does not need individual play-by-play or box scores. */
    public function scores(string $date): array
    {
        if ($scores = $this->cachedScores($date)) return $scores;
        $cache = Cache::store('file');
        $key = self::SCORES_CACHE;
        $unavailable = ['games'=>[], 'pending'=>0, 'unavailable'=>true];
        if ($date !== $this->day->today()->subDay()->toDateString()) return $unavailable;
        return $cache->lock($key.':lock', 10)->get(function () use ($date, $key, $unavailable) {
            if ($scores = $this->cachedScores($date)) return $scores;
            try {
                $data = Http::connectTimeout(2)->timeout(4)->get(self::NHL.'/score/'.$date)->throw()->json();
                if (!is_array($data['games'] ?? null)) throw new \RuntimeException('Missing NHL scores.');
                $games = [];
                $pending = 0;
                foreach ($data['games'] as $game) {
                    if (!self::eligible($game)) continue;
                    if (!self::final($game)) { ++$pending; continue; }
                    $games[] = [
                        'id'=>$game['id'],
                        'away'=>self::team($game['awayTeam']),
                        'home'=>self::team($game['homeTeam']),
                        'outcome'=>$game['gameOutcome']['lastPeriodType'] ?? $game['periodDescriptor']['periodType'] ?? 'REG',
                    ];
                }
                $result = compact('games', 'pending') + ['unavailable'=>false];
                $this->cacheDay($key, $date, $result, $pending || !$games ? 90 : 21600);
                return $result;
            } catch (\Throwable $e) {
                report($e);
                $this->cacheDay($key, $date, $unavailable, 30);
                return $unavailable;
            }
        }) ?: $unavailable;
    }

    private function unavailable(): array
    {
        return ['games'=>[], 'skaters'=>[], 'goalies'=>[], 'pending'=>0, 'partial'=>false, 'unavailable'=>true];
    }

    private static function eligible(array $game): bool
    {
        return in_array((int)($game['gameType'] ?? 0), [2, 3], true)
            && !in_array($game['gameScheduleState'] ?? '', ['PPD', 'CNCL'], true);
    }

    private static function final(array $game): bool
    {
        return self::eligible($game) && in_array($game['gameState'] ?? '', ['FINAL', 'OFF'], true);
    }

    public static function build(array $slate, array $details): array
    {
        $games = $players = [];
        $pending = 0;
        $partial = false;

        foreach ($slate as $game) {
            if (!self::eligible($game)) continue;
            if (!self::final($game)) { ++$pending; continue; }

            $id = $game['id'];
            $box = $details[$id]['boxscore']['playerByGameStats'] ?? [];
            $spots = $details[$id]['play-by-play']['rosterSpots'] ?? [];
            $names = [];
            foreach ($spots as $spot) {
                $names[$spot['playerId']] = trim(($spot['firstName']['default'] ?? '').' '.self::lastName($spot));
            }
            $partial = $partial || !$box || !$spots;
            $away = self::team($game['awayTeam']);
            $home = self::team($game['homeTeam']);
            $outcome = $game['gameOutcome']['lastPeriodType'] ?? $game['periodDescriptor']['periodType'] ?? 'REG';
            $path = $game['gameCenterLink'] ?? '';
            $periods = [];
            $gameGoalies = ['away'=>[], 'home'=>[]];
            $registered = [];

            foreach ($box as $side => $groups) {
                $team = $side === 'homeTeam' ? $home['code'] : $away['code'];
                foreach (['forwards'=>'F', 'defense'=>'D', 'goalies'=>'G'] as $group=>$pos) {
                    foreach ($groups[$group] ?? [] as $player) {
                        if (empty($player['toi']) || $player['toi'] === '00:00' || $player['toi'] === '0:00') continue;
                        $pid = $player['playerId'];
                        $row = &self::player($players, $pid, $team, ($names[$pid] ?? '') ?: ($player['name']['default'] ?? ''), $pos);
                        $row['gp']++;
                        $registered[$pid] = true;
                        if ($pos === 'G') {
                            $decision = $player['decision'] ?? '';
                            $won = $decision === 'W';
                            $extraTimeLoss = $decision === 'O' || ($decision === 'L' && in_array($outcome, ['OT','SO'], true));
                            $row['w'] += (int)$won;
                            $row['ol'] += (int)$extraTimeLoss;
                            $gameGoalies[$side === 'homeTeam' ? 'home' : 'away'][] = [
                                'name'=>$row['name'], 'toi'=>$player['toi'],
                                'decision'=>$won ? 'W' : ($extraTimeLoss ? ($outcome === 'SO' ? 'SOL' : 'OTL') : ($decision === 'L' ? 'L' : null)),
                            ];
                            // Remove the synthetic shootout tally. Both goalies can earn a shutout
                            // in a 1-0 shootout, but no individual bonus applies to a shared shutout.
                            $opponentGoals = $side === 'homeTeam' ? $away['score'] : $home['score'];
                            $ownGoals = $side === 'homeTeam' ? $home['score'] : $away['score'];
                            if ($outcome === 'SO' && $opponentGoals > $ownGoals) $opponentGoals--;
                            $row['sho'] += (int)($opponentGoals === 0 && isset($player['goalsAgainst']) && (int)$player['goalsAgainst'] === 0
                                && count(array_filter($groups['goalies'], fn($g) => !in_array($g['toi'] ?? '', ['', '00:00','0:00'], true))) === 1);
                        }
                        unset($row);
                    }
                }
            }

            foreach ($game['goals'] ?? [] as $goal) {
                $descriptor = $goal['periodDescriptor'] ?? [];
                $type = $descriptor['periodType'] ?? 'REG';
                if ($type === 'SO') continue; // Shootout attempts are not individual NHL goals.
                $period = (int)($descriptor['number'] ?? $goal['period'] ?? 1);
                $team = $goal['teamAbbrev'];
                $pid = $goal['playerId'];
                $goalName = trim(($goal['firstName']['default'] ?? '').' '.self::lastName($goal));
                $name = $goalName ?: ($names[$pid] ?? ($goal['name']['default'] ?? 'Unknown scorer'));
                $isHome = $team === $home['code'];
                $teamFinal = $isHome ? $home['score'] : $away['score'];
                $opponentFinal = $isHome ? $away['score'] : $home['score'];
                $running = (int)$goal[$isHome ? 'homeScore' : 'awayScore'];
                $winner = $outcome !== 'SO' && $teamFinal > $opponentFinal && $running === $opponentFinal + 1;
                $strength = strtolower($goal['strength'] ?? 'ev');
                $pp = in_array($strength, ['pp','ppg'], true);
                $sh = in_array($strength, ['sh','shg'], true);
                $row = &self::player($players, $pid, $team, $name);
                if (!isset($registered[$pid])) { $row['gp']++; $registered[$pid] = true; }
                $row['g']++;
                $row['ppg'] += (int)$pp;
                $row['shg'] += (int)$sh;
                $row['gwg'] += (int)$winner;
                unset($row);

                $assists = [];
                foreach ($goal['assists'] ?? [] as $assist) {
                    $aid = $assist['playerId'];
                    $assistName = ($names[$aid] ?? '') ?: ($assist['name']['default'] ?? 'Unknown player');
                    $row = &self::player($players, $aid, $team, $assistName);
                    if (!isset($registered[$aid])) { $row['gp']++; $registered[$aid] = true; }
                    $row['a']++;
                    unset($row);
                    $assists[] = ['name'=>$assistName, 'season'=>$assist['assistsToDate'] ?? null];
                }
                $clip = $goal['highlightClipSharingUrl'] ?? '';
                $periods[$period]['label'] = match ($type) {
                    'OT' => $period > 4 ? ($period-3).'OT' : 'Overtime',
                    default => match ($period) { 1=>'1st period', 2=>'2nd period', 3=>'3rd period', default=>'Period '.$period },
                };
                $periods[$period]['goals'][] = [
                    'name'=>$name, 'season'=>$goal['goalsToDate'] ?? null, 'assists'=>$assists,
                    'time'=>preg_replace('/^0(?=\d:)/', '', $goal['timeInPeriod'] ?? '0:00'), 'team'=>$team, 'pp'=>$pp, 'sh'=>$sh, 'winner'=>$winner,
                    'away'=>(int)$goal['awayScore'], 'home'=>(int)$goal['homeScore'],
                    'clip'=>preg_match('~^https://(?:www\.)?nhl\.com/video/[a-z0-9-]+$~iD', $clip) ? $clip : null,
                ];
            }
            $expected = $away['score'] + $home['score'] - (int)($outcome === 'SO');
            $partial = $partial || array_sum(array_map(fn($period) => count($period['goals']), $periods)) !== $expected;
            ksort($periods);
            foreach ($periods as &$period) {
                usort($period['goals'], fn($a,$b) => strnatcmp($a['time'],$b['time']));
            }
            unset($period);
            $games[] = compact('id','away','home','outcome','periods') + [
                'goalies'=>$gameGoalies,
                'url'=>preg_match('~^/gamecenter/[a-z0-9/-]+$~iD', $path) ? 'https://www.nhl.com'.$path : null,
            ];
        }

        $skaters = $goalies = [];
        foreach ($players as $row) {
            if ($row['pos'] === 'G') {
                $row['fpts'] = 2*$row['w'] + $row['ol'] + 3*$row['sho'] + 2*$row['g'] + $row['a'];
                $goalies[] = $row;
            } else {
                $row['fpts'] = $row['g']+$row['a']+$row['ppg']+$row['shg']+$row['gwg'];
                if ($row['fpts'] > 0) $skaters[] = $row;
            }
        }
        $sort = fn($a,$b) => ($b['fpts'] <=> $a['fpts']) ?: strnatcasecmp($a['name'],$b['name']);
        usort($skaters, $sort);
        usort($goalies, $sort);

        return compact('games','skaters','goalies','pending','partial') + ['unavailable'=>false];
    }

    private static function team(array $source): array
    {
        $code = $source['abbrev'];
        return ['code'=>$code, 'name'=>$source['name']['default'] ?? $code, 'score'=>(int)$source['score']];
    }

    private static function lastName(array $player): string
    {
        $name = $player['lastName']['default'] ?? '';
        foreach ($player['lastName'] ?? [] as $variant) {
            if (preg_match('/[^\x00-\x7f]/', $variant) && Str::ascii($variant) === Str::ascii($name)) return $variant;
        }
        return $name;
    }

    private static function &player(array &$rows, int $id, string $team, string $name, string $pos = '—'): array
    {
        $rows[$id] ??= compact('team','name','pos') + array_fill_keys(['gp','g','a','ppg','shg','gwg','w','ol','sho'], 0);
        if ($rows[$id]['pos'] === '—' && $pos !== '—') $rows[$id]['pos'] = $pos;
        if (strlen($name)>strlen($rows[$id]['name']) && !preg_match('/^[A-Z]\. /',$name)) $rows[$id]['name'] = $name;
        return $rows[$id];
    }

    public function statuses(array $recap, string $today): array
    {
        $teams = array_unique(array_column(array_merge($recap['skaters'],$recap['goalies']), 'team'));
        if (!$teams) return [];

        return PublicData::remember('recap-status:'.$today.':'.implode(',', $teams), 60, function () use ($today, $teams) {
            $roster = DB::table('active_fantasy_rosters')
                ->where('game_date', fn($q) => $q->from('active_fantasy_rosters')->where('game_date','<=',$today)->selectRaw('MAX(game_date)'))
                ->whereIn('nhl_team',$teams)->get(['player_name','nhl_team','fantasy_team_name']);
            $available = DB::table('active_daily_players')
                ->whereBetween('game_date', [$today, (new FantasyDay)->parse($today)->addDay()->toDateString()])
                ->whereIn('team',$teams)->orderByDesc('last_update')->get(['player_name','team','availability','waiver_day']);
            $lookup = [];
            foreach ($roster as $row) $lookup[self::statusKey($row->player_name,$row->nhl_team)] = $row->fantasy_team_name;
            foreach ($available as $row) {
                $status = strtolower((string)$row->availability);
                if (!in_array($status,['fa','w'],true)) continue;
                $lookup[self::statusKey($row->player_name,$row->team)] ??= $status === 'fa' ? 'FA' : ($row->waiver_day ? 'W ('.$row->waiver_day.')' : 'W');
            }
            return $lookup;
        });
    }

    public static function statusKey(string $name, string $team): string
    {
        if (str_contains($name, ',')) {
            [$last, $first] = explode(',', $name, 2);
            $name = $first.' '.$last;
        }
        return strtoupper($team).':'.preg_replace('/[^a-z0-9]/','',strtolower(Str::ascii($name)));
    }
}
