{{-- Customer copy of a quotation: rates only (no cost / profit). --}}
@extends('prints._document', ['docTitle' => 'QUOTATION', 'docNo' => $quotation->quotation_no])

@section('meta')
    <div><span>Quotation No</span> <strong>{{ $quotation->quotation_no }}</strong></div>
    <div><span>Quotation Date</span> {{ $quotation->quotation_date->format('d/m/Y') }}</div>
    <div><span>Customer</span> <strong>{{ $quotation->customer->name ?? '—' }}</strong></div>
    <div><span>Valid Until</span> {{ optional($quotation->valid_until)->format('d/m/Y') ?: '—' }}</div>
@endsection

@section('body')
    @include('quotations._items', ['quotation' => $quotation, 'internal' => false])
    <p class="muted" style="margin-top:14px">Hotel rates are per room per night. Rates are subject to availability at the time of booking{{ $quotation->valid_until ? ' and valid until ' . $quotation->valid_until->format('d/m/Y') : '' }}.</p>
@endsection
