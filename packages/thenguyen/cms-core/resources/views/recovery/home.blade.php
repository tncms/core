@extends('cms::recovery.layout')
@section('content')
    @if ($notice)<p class="note">Result: {{ $notice }}</p>@endif
    <h2>Configured active plugins</h2>
    <table>
        <tr><th>Plugin</th><th>State</th><th></th></tr>
        @forelse ($plugins as $slug => $state)
            <tr><td>{{ $slug }}</td><td>{{ $state }}</td><td>
                <form class="inline" method="POST" action="/tncms-recovery/plugins/{{ $slug }}/deactivate">
                    <input type="hidden" name="_token" value="{{ $csrf }}"><button type="submit">Deactivate</button>
                </form>
            </td></tr>
        @empty
            <tr><td colspan="3">None.</td></tr>
        @endforelse
    </table>
    <h2>Installed plugins</h2>
    <table>
        <tr><th>Plugin</th><th>Version</th></tr>
        @foreach ($installed as $p)<tr><td>{{ $p['slug'] }}</td><td>{{ $p['version'] }}</td></tr>@endforeach
    </table>
    <h2>Theme</h2>
    <p>Committed: {{ $theme['committed'] ?? '(none)' }} ({{ $theme['state'] ?? 'default' }})</p>
    <form method="POST" action="/tncms-recovery/theme/fallback">
        <input type="hidden" name="_token" value="{{ $csrf }}"><button type="submit">Switch to the Core default theme (next normal boot)</button>
    </form>
    <h2>Interrupted lifecycle operations</h2>
    <table>
        <tr><th>Operation</th><th>Target</th><th>Started</th></tr>
        @forelse ($incomplete as $row)
            <tr><td>{{ $row['action'] }}</td><td>{{ $row['target'] }}</td><td>{{ $row['occurred_at'] }}</td></tr>
        @empty
            <tr><td colspan="3">None.</td></tr>
        @endforelse
    </table>
    <form method="POST" action="/tncms-recovery/caches/reconcile">
        <input type="hidden" name="_token" value="{{ $csrf }}"><button type="submit">Reconcile caches</button>
    </form>
    <form method="POST" action="/tncms-recovery/end">
        <input type="hidden" name="_token" value="{{ $csrf }}"><button type="submit">End recovery</button>
    </form>
@endsection
