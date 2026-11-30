@extends('layouts.app')
@section('title', 'Daily Recap · ECFHL')
@push('styles')
<link rel="stylesheet" href="/recap.css?v={{ hash_file('sha256', base_path('public/recap.css')) }}">
@endpush
@section('content')
@php
    $gameCount = count($recap['games']);
    $top = $recap['skaters'][0]['fpts'] ?? 0;
    $topNhl = max(array_merge([0], array_map(fn($p) => $p['g'] + $p['a'], $recap['skaters'])));
    $fantasyLeaders = array_column(array_filter($recap['skaters'], fn($p) => $p['fpts'] === $top), 'name');
    $nhlLeaders = array_column(array_filter($recap['skaters'], fn($p) => $p['g'] + $p['a'] === $topNhl), 'name');
@endphp
<div class="shell recap">
  <header class="recap-hero">
    <div>
      <div class="eyebrow">Around the league</div>
      <h1>Daily Recap</h1>
      <p><time datetime="{{ $selected->toDateString() }}">{{ $selected->format('l, F j, Y') }}</time></p>
    </div>
    <form action="{{ route('recap') }}" method="get" class="recap-date">
      <a href="{{ route('recap',['date'=>$selected->subDay()->toDateString()]) }}" aria-label="Previous day">&larr;</a>
      <div><label for="recap-date">Game date</label>
      <input id="recap-date" type="date" name="date" value="{{ $selected->toDateString() }}" max="{{ $today->toDateString() }}" required></div>
      <button type="submit">Go</button>
      @if($selected->lt($today))
      <a href="{{ route('recap',['date'=>$selected->addDay()->toDateString()]) }}" aria-label="Next day">&rarr;</a>
      @endif
    </form>
  </header>

  @if($recap['unavailable'])
    <p class="recap-notice">NHL results are temporarily unavailable. Try this date again shortly.</p>
  @elseif(!$gameCount)
    <p class="recap-notice">{{ $recap['pending'] ? 'No games are final yet. Check back after the first game ends.' : 'No NHL regular-season or playoff games on this date.' }}</p>
  @else
    @if($recap['pending'] || $recap['partial'])
      <p class="recap-notice">
        @if($recap['pending']) Only completed games are shown. @endif
        @if($recap['partial']) Some NHL details are delayed. Player names, positions or goalie results may be incomplete. @endif
      </p>
    @endif
    <nav class="recap-jumps" aria-label="Recap sections"><a href="#recap-games">Scoring plays</a><a href="#recap-skaters">Skater leaders</a><a href="#recap-goalies">Goalies</a></nav>
    <section id="recap-games" class="recap-section">
      <h2>Scoring plays</h2>
      <p class="recap-note">Parentheses show season goals or assists through that play. Times are elapsed in each period.</p>
      <div class="recap-games">
      @foreach($recap['games'] as $game)
        <details class="recap-card recap-game" id="recap-game-{{ $game['id'] }}">
          <summary class="recap-score">
            <span>{{ $game['away']['name'] }} <b>{{ $game['away']['score'] }}</b></span>
            <span class="recap-final">Final{{ $game['outcome'] === 'REG' ? '' : ' / '.$game['outcome'] }}</span>
            <span><b>{{ $game['home']['score'] }}</b> {{ $game['home']['name'] }}</span>
            <span class="recap-game-chevron" aria-hidden="true"></span>
          </summary>
          <section class="recap-game-goalies" aria-label="Goalies who played">
            <h3>Goalies</h3>
            <div class="recap-goalie-teams">
              @foreach(['away','home'] as $side)
                <div>
                  <h4>{{ $game[$side]['name'] }}</h4>
                  <ul>
                    @forelse($game['goalies'][$side] as $goalie)
                      <li>
                        <strong>{{ $goalie['name'] }}</strong>
                        <span>{{ $goalie['toi'] }} TOI
                          @if($goalie['decision']) · <abbr title="{{ ['W'=>'Win','L'=>'Regulation loss','OTL'=>'Overtime loss','SOL'=>'Shootout loss'][$goalie['decision']] }}">{{ $goalie['decision'] }}</abbr>@endif
                        </span>
                      </li>
                    @empty
                      <li><span>Not available</span></li>
                    @endforelse
                  </ul>
                </div>
              @endforeach
            </div>
          </section>
          @forelse($game['periods'] as $period)
            <h3 class="recap-period">{{ $period['label'] }}</h3>
            <ol class="recap-goals">
            @foreach($period['goals'] as $goal)
              <li>
                <div class="recap-clock"><time>{{ $goal['time'] }}</time><span>{{ $goal['team'] }}</span></div>
                <div class="recap-play">
                  <strong>{{ $goal['name'] }}</strong>@if($goal['season'] !== null) <span class="recap-note">({{ $goal['season'] }} G)</span>@endif
                  @if($goal['pp']) <span class="recap-chip">PP</span>@endif
                  @if($goal['sh']) <span class="recap-chip">SH</span>@endif
                  @if($goal['winner']) <span class="recap-chip recap-chip--winner">GWG</span>@endif
                  <small>
                    @forelse($goal['assists'] as $assist)
                      {{ $loop->first ? (count($goal['assists']) === 1 ? 'Assist: ' : 'Assists: ') : ', ' }}{{ $assist['name'] }}@if($assist['season'] !== null) ({{ $assist['season'] }} A)@endif
                    @empty
                      Unassisted
                    @endforelse
                  </small>
                </div>
                <div class="recap-running" aria-label="{{ $game['away']['code'] }} {{ $goal['away'] }}, {{ $game['home']['code'] }} {{ $goal['home'] }}">
                  {{ $goal['away'] }}–{{ $goal['home'] }}
                  @if($goal['clip'])<a href="{{ $goal['clip'] }}" aria-label="Watch the {{ $goal['name'] }} goal">Clip</a>@endif
                </div>
              </li>
            @endforeach
            </ol>
          @empty
            <p class="recap-note recap-game-note">{{ $game['outcome'] === 'SO' && $game['away']['score'] + $game['home']['score'] === 1 ? 'Scoreless through overtime.' : 'Scoring plays are not available for this game yet.' }}</p>
          @endforelse
          <footer class="recap-game-note">
            @if($game['outcome'] === 'SO')<span>Shootout attempts do not count as individual goals.</span>@endif
            @if($game['url'])<a href="{{ $game['url'] }}">NHL Gamecenter &rarr;</a>@endif
          </footer>
        </details>
      @endforeach
      </div>
    </section>
    @foreach(['skaters'=>['Skater leaders', ['gp'=>'GP','g'=>'G','a'=>'A','ppg'=>'PPG','shg'=>'SHG','gwg'=>'GWG']], 'goalies'=>['Goalies', ['gp'=>'GP','w'=>'W','ol'=>'OL+ShL','sho'=>'SHO','g'=>'G','a'=>'A']]] as $group=>[$title,$columns])
      <section id="recap-{{ $group }}" class="recap-section">
        <h2>{{ $title }}</h2>
        @if($group === 'skaters' && $topNhl)
          <p class="recap-note"><strong>NHL points:</strong> {{ implode(', ', $nhlLeaders) }} ({{ $topNhl }}). <strong>ECFHL points:</strong> {{ implode(', ', $fantasyLeaders) }} ({{ $top }} FPts).</p>
        @endif
        <p class="recap-note">{{ $group === 'skaters' ? 'Skaters with fantasy points, ranked by FPts.' : 'Goalies who appeared, ranked by FPts.' }} Sta is the latest collected fantasy team or availability. A dash means unverified. FPts are individual results, not points credited to fantasy lineups.</p>
        @if($recap[$group])
          <div class="recap-card recap-scroll" tabindex="0" role="region" aria-label="{{ $title }} table">
            <table class="recap-table">
              <caption class="recap-sr">{{ $title }} on {{ $selected->format('F j, Y') }}</caption>
              <thead><tr><th scope="col">Player</th><th scope="col"><abbr title="Fantasy status">Sta</abbr></th><th scope="col">FPts</th>
              @foreach($columns as $label)<th scope="col">{{ $label }}</th>@endforeach
              </tr></thead>
              <tbody>
              @foreach($recap[$group] as $player)
                <tr>
                  <th scope="row">{{ $player['name'] }}<small>{{ $player['pos'] }} · {{ $player['team'] }}</small></th>
                  <td>{{ $statuses[\App\Support\DailyRecap::statusKey($player['name'],$player['team'])] ?? '—' }}</td>
                  <td><strong class="recap-points">{{ $player['fpts'] }}</strong></td>
                  @foreach($columns as $key=>$label)<td>{{ $player[$key] }}</td>@endforeach
                </tr>
              @endforeach
              </tbody>
            </table>
          </div>
        @else
          <p class="recap-notice">{{ $group === 'goalies' ? 'No goalie results are available yet.' : 'No skaters recorded a fantasy point.' }}</p>
        @endif
      </section>
    @endforeach
  @endif
  <footer class="recap-source"><a href="https://www.nhl.com/scores/{{ $selected->toDateString() }}">NHL scoreboards</a><span>Fantasy points calculated using ECFHL scoring.</span></footer>
</div>
<script>
  (() => {
    function openLinkedGame() {
      const id = location.hash.slice(1);
      if (!/^recap-game-[0-9]+$/.test(id)) return;
      const game = document.getElementById(id);
      if (!game?.matches('details.recap-game')) return;
      game.open = true;
      game.scrollIntoView({block:'start'});
    }
    openLinkedGame();
    addEventListener('hashchange', openLinkedGame);
  })();
</script>
@endsection
