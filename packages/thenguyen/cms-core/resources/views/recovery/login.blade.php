@extends('cms::recovery.layout')
@section('content')
    <p>This site is in recovery mode. Sign in with a recovery code and the password of the Super Administrator who issued it.</p>
    @if ($error)<p class="note">{{ $error }}</p>@endif
    <form method="POST" action="/tncms-recovery/login" autocomplete="off">
        <input type="hidden" name="_token" value="{{ $pre }}">
        <label for="email">E-mail</label><input id="email" type="email" name="email" required>
        <label for="password">Password</label><input id="password" type="password" name="password" required>
        <label for="code">Recovery code</label><input id="code" type="text" name="code" required spellcheck="false">
        <p><button type="submit">Sign in to recovery</button></p>
    </form>
@endsection
