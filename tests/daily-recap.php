<?php
require __DIR__.'/season-players.php';

use App\Support\DailyRecap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$fixtures = json_decode(file_get_contents(__DIR__.'/fixtures/daily-recap-2026-11-29.json'), true, flags: JSON_THROW_ON_ERROR);
$slate = $fixtures['score']['games'];
$details = $fixtures['details'];
$recap = DailyRecap::build($slate, $details);
$skaters = collect($recap['skaters'])->keyBy('name');
$goalies = collect($recap['goalies'])->keyBy(fn($row) => DailyRecap::statusKey($row['name'], $row['team']));
verifySeason(count($recap['games']) === 2 && count($skaters) === 26 && count($goalies) === 4, 'Sunday slate, skater leader or goalie counts do not match Fantrax.');
verifySeason($skaters['Teuvo Teräväinen']['fpts'] === 4 && $skaters['Teuvo Teräväinen']['g'] === 2 && $skaters['Teuvo Teräväinen']['a'] === 1, 'Teräväinen daily breakdown is incorrect.');
verifySeason($skaters['Morgan Geekie']['fpts'] === 4 && $skaters['Morgan Geekie']['gwg'] === 1 && $skaters['Morgan Geekie']['ppg'] === 1, 'PP and game winner bonuses must stack.');
verifySeason($goalies['VAN:leevimerilainen']['fpts'] === 1 && $goalies['CHI:spencerknight']['fpts'] === 2, 'Goalie decision scoring is incorrect.');
verifySeason(array_column($recap['games'][0]['goalies']['away'], 'name') === ['Filip Gustavsson'] && array_column($recap['games'][0]['goalies']['home'], 'name') === ['Spencer Knight'], 'Game goalie lists must exclude unused backups.');
verifySeason($recap['games'][1]['goalies']['away'][0]['decision'] === 'OTL', 'An overtime loss must appear in the correct game.');
$reliefDetails = $details;
$reliefDetails[$slate[0]['id']]['boxscore']['playerByGameStats']['awayTeam']['goalies'][0]['toi'] = '5:00';
$relief = DailyRecap::build([$slate[0]], $reliefDetails);
verifySeason(count($relief['games'][0]['goalies']['away']) === 2, 'Both goalies must appear when there is a substitution.');
$ot = $recap['games'][1]['periods'][4]['goals'][0];
verifySeason($ot['season'] === 7 && $ot['assists'][0]['name'] === 'JJ Peterka' && $ot['assists'][0]['season'] === 11, 'Season totals must reflect the scoring play.');
$shootout = $slate[1];
$shootout['gameOutcome']['lastPeriodType'] = 'SO';
$shootout['goals'][6]['periodDescriptor']['periodType'] = 'SO';
$so = DailyRecap::build([$shootout], $details);
verifySeason(!isset($so['games'][0]['periods'][4]) && collect($so['skaters'])->sum('gwg') === 0, 'Shootout goals cannot become individual goals or game winners.');
$shootout['goals'] = [];
$shootout['awayTeam']['score'] = 0;
$shootout['homeTeam']['score'] = 1;
$doubleShutoutDetails = $details;
foreach (['awayTeam','homeTeam'] as $side) {
    foreach ($doubleShutoutDetails[$shootout['id']]['boxscore']['playerByGameStats'][$side]['goalies'] as &$goalie) $goalie['goalsAgainst'] = 0;
    unset($goalie);
}
$doubleShutout = DailyRecap::build([$shootout], $doubleShutoutDetails);
verifySeason(array_column($doubleShutout['goalies'], 'fpts') === [5,4], 'In a 1-0 shootout, both solo goalies earn the shutout.');
$partial = DailyRecap::build([$slate[0]], []);
verifySeason($partial['partial'] && count($partial['skaters']) > 0 && !$partial['goalies'], 'A partial recap must preserve goal events, not fabricate goalie rows.');

CarbonImmutable::setTestNow('2026-11-30T18:00:00Z');
Cache::store('file')->forget('daily-recap:latest:v1');
Cache::store('file')->forget('daily-recap-scores:latest:v1');
$patterns = ['https://api-web.nhle.com/v1/score/2026-11-29'=>Http::response($fixtures['score'])];
foreach ($details as $id=>$data) {
    foreach ($data as $kind=>$value) $patterns["https://api-web.nhle.com/v1/gamecenter/$id/$kind"] = Http::response($value);
}
Http::fake($patterns);
Http::preventStrayRequests();

$home = seasonRequest('/')->getContent();
verifySeason(str_contains($home,'/recap/scores?date=2026-11-29') && str_contains($home,'View full recap') && str_contains($home,'/recap?date=2026-11-29'), 'Home must show a dedicated dated recap panel with a full recap link.');
verifySeason((bool) preg_match('/<section class="overview-home__card" aria-labelledby="home-recap-heading">\s*<div class="overview-home__title">\s*<h2 id="home-recap-heading">Daily Recap<\/h2>\s*<a class="recap-home-link"/', $home), 'Recap must use the same Home panel header, with the full recap link in the header.');
verifySeason(Http::recorded()->isEmpty(), 'Home must not wait on the NHL score feed.');
$fragment = seasonRequest('/recap/scores?date=2026-11-29');
verifySeason($fragment->getStatusCode() === 200 && str_contains($fragment->getContent(),'<b>4</b> BOS') && str_contains($fragment->getContent(),'Final/OT'), 'Lightweight scoreboard must show both Sunday results, including OT.');
verifySeason(Http::recorded()->count() === 1 && Http::recorded(fn($request) => str_ends_with($request->url(), '/score/2026-11-29'))->count() === 1, 'Score strip must fetch only the scoreboard.');
$home = seasonRequest('/')->getContent();
verifySeason(!str_contains($home,'data-home-recap-scores=') && str_contains($home,'<b>4</b> BOS') && str_contains($home,'overview-recap__game'), 'Home should serve cached scores without another fetch.');
verifySeason(Http::recorded()->count() === 1, 'Home score cache must not fetch upstream.');
if ($file = getenv('ECFHL_HOME_RECAP_QA_HTML')) file_put_contents($file, $home);

DB::table('active_fantasy_rosters')->insert(['game_date'=>'2026-11-30','fantasy_team_id'=>'recap-team','fantasy_team_name'=>'Recap Test Team','player_id'=>'recap-player','player_name'=>'Geekie, Morgan','nhl_team'=>'BOS']);
DB::table('active_daily_players')->insert(['game_date'=>'2026-11-30','player_name'=>'Teravainen, Teuvo','team'=>'CHI','availability'=>'FA']);
$html = seasonRequest('/recap')->getContent();
verifySeason(str_contains($html,'Sunday, November 29, 2026') && !str_contains($html,'class="recap-overview"') && str_contains($html,'id="recap-game-'.$slate[0]['id'].'"') && str_contains($html,'Recap Test Team'), 'The recap route must render yesterday without summary boxes, with direct game targets and verified fantasy status.');
verifySeason(str_contains($html,'<h2>Scoring plays</h2>') && str_contains($html,'(7 G)') && str_contains($html,'(11 A)'), 'Goal and assist totals must render in parentheses.');
verifySeason(substr_count($html,'<details class="recap-card recap-game"') === 2 && !preg_match('/<details class="recap-card recap-game"[^>]*\sopen[\s>]/', $html), 'Both game cards must start collapsed.');
verifySeason(substr_count($html,'<summary class="recap-score">') === 2 && substr_count($html,'aria-label="Goalies who played"') === 2, 'Use score headers to reveal goalie and scoring details within each game.');
foreach (['FPts','GP','PPG','SHG','GWG','OL+ShL','SHO'] as $heading) verifySeason(str_contains($html,'>'.$heading.'</th>'), 'Missing recap column '.$heading);
foreach (['Age','Opp','Con','FP/G','Ros','+/-'] as $heading) verifySeason(!str_contains($html,'>'.$heading.'</th>'), 'Unwanted recap column '.$heading);
verifySeason(str_contains(seasonRequest('/')->getContent(),'class="recap-home-link" href='), 'Home must link to Daily Recap.');
if ($file = getenv('ECFHL_RECAP_QA_HTML')) file_put_contents($file, $html);
verifySeason(!str_contains($html, 'id="recap-date"') && str_contains($html, 'Older dates on Fantrax') && str_contains($html, '/092zcn40molvao69/players'), 'Latest recap must use the Fantrax archive link instead of a date picker.');
function recapResponse(string $url) {
    global $kernel;
    $request = \Illuminate\Http\Request::create($url);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
}
$archive = recapResponse('/recap?date=2026-11-28');
verifySeason($archive->getStatusCode() === 302 && str_contains($archive->headers->get('Location'), 'startDate=2026-11-28;endDate=2026-11-28;timeframeTypeCode=BY_DATE'), 'Older links should open the same date on Fantrax.');
verifySeason(recapResponse('/recap?date=2026-12-02')->getStatusCode() === 404 && recapResponse('/recap?date=2026-11-31')->getStatusCode() === 422, 'Future and invalid recap dates must not fetch data.');
verifySeason(recapResponse('/recap/scores?date[]=2026-11-29')->getStatusCode() === 404, 'Score fragment should reject invalid dates.');
$midnight = CarbonImmutable::create(2026, 12, 1, 0, 0, 0, \App\Support\FantasyDay::TIMEZONE);
CarbonImmutable::setTestNow($midnight->subMinute());
Cache::store('file')->forget('daily-recap:latest:v1');
Cache::store('file')->forget('daily-recap-scores:latest:v1');
seasonRequest('/recap/scores?date=2026-11-29');
seasonRequest('/recap?date=2026-11-29');
verifySeason(Cache::store('file')->get('daily-recap:latest:v1')['date'] === '2026-11-29', 'One dated result must be in the recap cache before rollover.');
$requests = Http::recorded()->count();
CarbonImmutable::setTestNow($midnight->addSecond());
verifySeason(recapResponse('/recap/scores?date=2026-11-29')->getStatusCode() === 404, 'Stale Home panels must not fetch or cache an old slate after midnight.');
verifySeason(recapResponse('/recap?date=2026-11-29')->getStatusCode() === 302, 'The previous recap link must become a Fantrax link after midnight.');
verifySeason(str_contains(seasonRequest('/')->getContent(), '/recap/scores?date=2026-11-30'), 'Fresh Home must roll to the latest slate.');
verifySeason(Cache::store('file')->get('daily-recap:latest:v1') === null && Cache::store('file')->get('daily-recap-scores:latest:v1') === null, 'Both cached records must expire at fantasy midnight.');
verifySeason(Http::recorded()->count() === $requests, 'Historic routes and the cold Home page must make no upstream recap requests.');

Cache::store('file')->forget('daily-recap:latest:v1');
Cache::store('file')->forget('daily-recap-scores:latest:v1');
CarbonImmutable::setTestNow();
echo "Daily recap checks passed: Sunday results, goal chronology, season totals, ECFHL bonuses, shootout handling, limited feeds and Home navigation.\n";
