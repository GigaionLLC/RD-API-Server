{{--
    Read-only setting rows: label, one help line, the effective value, and where it comes from.
    $rows comes from App\Support\SettingsCatalog (already resolved).
--}}
<dl class="rd-setting-list">
    @foreach ($rows as $row)
        <div class="rd-setting-row">
            <dt class="rd-setting-row__copy">
                <span class="rd-setting-row__label">{{ $row['label'] }}</span>
                <span class="rd-help">{{ $row['help'] }}</span>
            </dt>
            <dd class="rd-setting-row__value">
                @if (! empty($row['tone']))
                    <span class="rd-badge rd-badge--{{ $row['tone'] }}">{{ $row['display'] }}</span>
                @else
                    <span class="rd-mono rd-setting-row__text">{{ $row['display'] !== '' ? $row['display'] : 'Not set' }}</span>
                @endif
                @include('admin.settings._source', ['source' => $row['source']])
            </dd>
        </div>
    @endforeach
</dl>
