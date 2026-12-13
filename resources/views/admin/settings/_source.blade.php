{{-- Where a value comes from. $source: ['kind' => env|config|default|stored, 'var' => VAR_NAME] --}}
@if ($source['kind'] === 'env')
    <span class="rd-badge rd-badge--info rd-source-badge" title="Change it in the environment and restart the server.">
        <i class="ri-terminal-box-line" aria-hidden="true"></i> Set by environment ({{ $source['var'] }})
    </span>
@elseif ($source['kind'] === 'config')
    <span class="rd-badge rd-badge--muted rd-source-badge" title="Configured outside the console.">
        Configured ({{ $source['var'] }})
    </span>
@elseif ($source['kind'] === 'stored')
    <span class="rd-badge rd-badge--muted rd-source-badge">Saved here</span>
@else
    <span class="rd-badge rd-badge--muted rd-source-badge" title="Set {{ $source['var'] }} in the environment to change it.">
        Default ({{ $source['var'] }})
    </span>
@endif
