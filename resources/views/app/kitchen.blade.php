@extends('layouts.app')
@section('title', 'شاشة التجهيز')
@section('content')
<div class="row between"><h1>شاشة التجهيز</h1>@include('app.partials.branch-picker')</div>
<div data-poll="{{ route('app.kitchen.board', ['branch' => $branch->id]) }}">@include('app.partials.board', ['kitchen' => true])</div>
@endsection
