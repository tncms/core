{{-- Normal-context recovery kit page (AR-1 §3.1). Plain Blade, no Livewire: codes are rendered once and never stored. --}}
@extends('cms::recovery.layout')
@section('content')
    <h2>Recovery kit</h2>
    @if ($codes !== null)
        <p class="note">Store these codes offline now. Each works once, together with your password, for {{ $days }} days. They will not be shown again.</p>
        <ul>@foreach ($codes as $code)<li><code>{{ $code }}</code></li>@endforeach</ul>
    @elseif ($hasKit)
        <p>You hold a valid recovery kit. Issuing a new kit invalidates every older code.</p>
    @else
        <p class="note">You hold no valid recovery kit. Without one, recovery without shell access is not possible.</p>
    @endif
    <form method="POST" action="{{ route('tncms.recovery_kit.issue') }}">@csrf<button type="submit">Issue a new kit</button></form>
    <form method="POST" action="{{ route('tncms.recovery_kit.revoke') }}">@csrf<button type="submit">Revoke my kit</button></form>
    <p><a href="/{{ trim((string) config('cms.admin_path', 'admin'), '/') }}">Back to the admin</a></p>
@endsection
