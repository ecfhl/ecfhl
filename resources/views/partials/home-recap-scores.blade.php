@if($recapScores['unavailable'])
  <p class="overview-home__empty">NHL scores are temporarily unavailable.</p>
@elseif(!$recapScores['games'])
  <p class="overview-home__empty">{{ $recapScores['pending'] ? 'No games have finished yet.' : 'No NHL games last night.' }}</p>
@else
  <ul class="overview-recap__scores" aria-label="Last night’s final NHL scores">
    @foreach($recapScores['games'] as $score)
      @php $awayWon = $score['away']['score'] > $score['home']['score']; @endphp
      <li>
        <a class="overview-recap__game" href="{{ route('recap', ['date'=>$recapDate->toDateString()]) }}#recap-game-{{ $score['id'] }}"
           aria-label="{{ $score['away']['name'] }} {{ $score['away']['score'] }}, {{ $score['home']['name'] }} {{ $score['home']['score'] }}, {{ match($score['outcome']) { 'OT'=>'final in overtime', 'SO'=>'final in a shootout', default=>'final' } }}. View scoring plays.">
          <span class="{{ $awayWon ? 'overview-recap__winner' : '' }}">{{ $score['away']['code'] }} <b>{{ $score['away']['score'] }}</b></span>
          <small>{{ match($score['outcome']) { 'OT'=>'Final/OT', 'SO'=>'Final/SO', default=>'Final' } }}</small>
          <span class="{{ !$awayWon ? 'overview-recap__winner' : '' }}"><b>{{ $score['home']['score'] }}</b> {{ $score['home']['code'] }}</span>
        </a>
      </li>
    @endforeach
  </ul>
  @if($recapScores['pending'])<p class="overview-home__empty">Only completed games are shown.</p>@endif
@endif
