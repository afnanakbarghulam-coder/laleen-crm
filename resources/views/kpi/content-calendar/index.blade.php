@extends('layouts.app')
@section('title', 'Monthly Content Calendar')

@php
    $resolvedCalendarMode = $calendarMode ?? (isset($monthlyCalendar) ? 'monthly' : 'weekly');
@endphp

@section('content')
    @if ($resolvedCalendarMode === 'weekly')
        @include('kpi.content-calendar.partials._weekly-legacy')
    @else
        @include('kpi.content-calendar.partials._monthly-workspace')
    @endif
@endsection
