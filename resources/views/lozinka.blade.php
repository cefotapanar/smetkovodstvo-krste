@extends('projekt.layout')

@section('title', 'Нова лозинка — Сметководство КРСТЕ')

@section('head')
<style>
  .wrap { min-height: 100vh; display: grid; place-items: center; padding: 16px; }
  .card { width: 100%; max-width: 380px; background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 28px 26px; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  .sub { color: var(--muted); margin: 0 0 20px; font-size: 14px; }
  label { display: block; font-size: 13px; color: var(--muted); margin: 12px 0 4px; }
  .row { display: flex; align-items: center; justify-content: space-between; margin-top: 18px; }
</style>
@endsection

@section('body')
<div class="wrap">
  <form class="card" method="post" action="{{ route('lozinka') }}">
    @csrf
    <h1>Нова лозинка</h1>
    <p class="sub">{{ $mora ? 'Најавени сте со привремена лозинка. Поставете своја за да продолжите.' : 'Програмите на сите компјутери ќе побараат нова најава.' }}</p>

    @if ($errors->any())
      <div class="errors">{{ $errors->first() }}</div>
    @endif

    @unless ($mora)
      <label for="current">Сегашна лозинка</label>
      <input id="current" type="password" name="current" required autofocus autocomplete="current-password">
    @endunless

    <label for="password">Нова лозинка (најмалку 10 знаци)</label>
    <input id="password" type="password" name="password" required minlength="10" @if ($mora) autofocus @endif autocomplete="new-password">

    <label for="password_confirmation">Повтори ја новата</label>
    <input id="password_confirmation" type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">

    <div class="row">
      <span>@unless ($mora)<a href="{{ route('projekt') }}">Назад</a>@endunless</span>
      <button class="btn" type="submit">Зачувај</button>
    </div>
  </form>
</div>
@endsection
