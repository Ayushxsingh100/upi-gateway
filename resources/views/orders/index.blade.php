@extends('layouts.app')
@section('title', 'Orders')
@section('subtitle', $environment === 'sandbox' ? 'Simulated TEST payments, isolated from Live transactions.' : 'Every Live payment request created from the API or dashboard.')
@section('actions')
    <a href="{{ route('orders.create') }}" class="btn btn-primary"><x-icon name="plus" class="w-4 h-4" /> Payment link</a>
@endsection

@section('content')
<nav aria-label="Payment environment" class="mb-5 inline-flex rounded-lg bg-slate-100 p-1 text-sm font-medium">
    <a href="{{ route('orders.index', ['environment' => 'live']) }}" @if ($environment === 'live') aria-current="page" @endif class="rounded-md px-4 py-2 {{ $environment === 'live' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Live</a>
    <a href="{{ route('orders.index', ['environment' => 'sandbox']) }}" @if ($environment === 'sandbox') aria-current="page" @endif class="rounded-md px-4 py-2 {{ $environment === 'sandbox' ? 'bg-amber-400 text-amber-950 shadow-sm' : 'text-slate-500' }}">Sandbox · TEST</a>
</nav>
@if ($environment === 'sandbox')
    <div class="mb-5 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200">Sandbox orders never affect Live balances, limits, or provider accounts.</div>
@endif
@php
    $current = $status;
    $tabs = ['' => ['All', $counts->sum()], 'review' => ['Needs review', $counts['review'] ?? 0], 'paid' => ['Paid', $counts['paid'] ?? 0], 'pending' => ['Pending', $counts['pending'] ?? 0], 'failed' => ['Failed', $counts['failed'] ?? 0], 'expired' => ['Expired', $counts['expired'] ?? 0]];
@endphp
<div class="card overflow-hidden">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 px-5 py-3 border-b border-slate-100">
        <nav aria-label="Order status" class="flex gap-1 overflow-x-auto -mx-1">
            @foreach ($tabs as $value => [$label, $count])
                <a href="{{ route('orders.index', array_filter(['status' => $value] + $filters, fn ($filter) => $filter !== '')) }}" @if ($current === $value) aria-current="page" @endif @class([
                    'inline-flex items-center gap-2 whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition',
                    'bg-slate-900 text-white' => $current === $value,
                    'text-slate-600 hover:bg-slate-100' => $current !== $value,
                ])>
                    {{ $label }}
                    <span @class(['rounded-full px-1.5 text-xs tabular-nums', 'bg-white/20' => $current === $value, 'bg-slate-100 text-slate-500' => $current !== $value])>{{ $count }}</span>
                </a>
            @endforeach
        </nav>
        <form method="get" action="{{ route('orders.index') }}" class="flex flex-wrap items-end gap-2">
            <input type="hidden" name="environment" value="{{ $environment }}">
            @if ($current)<input type="hidden" name="status" value="{{ $current }}">@endif
            <label for="order-search" class="sr-only">Order ID, reference or UTR</label>
            <input id="order-search" name="q" value="{{ $search }}" placeholder="Order ID, reference or UTR" class="input">
            <label for="orders-date-from" class="text-sm">Created from
                <input id="orders-date-from" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="input">
            </label>
            <label for="orders-date-to" class="text-sm">Created through
                <input id="orders-date-to" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="input">
            </label>
            <button type="submit" class="btn btn-secondary">Search</button>
        </form>
    </div>

    @if ($dateError !== '')
        <div role="alert" class="px-5 py-3 text-sm text-red-700">{{ $dateError }}</div>
    @endif
    @if ($orders->isEmpty() && (count($filters) > 1 || $dateError !== ''))
        <x-empty icon="receipt" title="No matching orders" text="Try a different search or clear your filters.">
            <a href="{{ route('orders.index', ['environment' => $environment]) }}" class="btn btn-secondary">Clear filters</a>
        </x-empty>
    @else
        @include('orders._table')
    @endif

    @if ($orders->hasPages())
        <div class="px-5 py-3 border-t border-slate-100">{{ $orders->links() }}</div>
    @endif
</div>
@endsection
