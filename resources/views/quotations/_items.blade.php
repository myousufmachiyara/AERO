{{--
    Quotation rows grouped by section + summary.
    $internal = true (Show page): Cost, Rate, totals and Profit.
    $internal = false (customer print): Rate only, no cost or profit.
--}}
@php
    $internal = $internal ?? true;
    $groups = $quotation->items->groupBy('item_type');
    $n = fn ($v) => number_format((float) $v, 2);
    $cols = [
        'hotel' => ['Hotel Name', 'Room Type', 'Nights', 'Rooms'],
        'ticket' => ['Airline', 'Flight #'],
        'visa' => ['Visa Type', 'Date'],
        'transport' => ['Sector', 'Vehicle'],
        'other' => ['Service Type'],
    ];
    $cells = function ($i) {
        return match ($i->item_type) {
            'hotel' => [optional($i->hotel)->name, $i->room_type, $i->nights, $i->rooms],
            'ticket' => [optional($i->airline)->name, $i->flight_no],
            'visa' => [optional($i->visaType)->name, optional($i->visa_date)->format('d/m/Y')],
            'transport' => [trim(($i->sector_from ?? '') . ($i->sector_to ? ' → ' . $i->sector_to : '')), optional($i->vehicle)->name],
            default => [optional($i->service)->name],
        };
    };
    $tableClass = $internal ? 'table table-bordered table-sm' : '';
@endphp

@if($quotation->items->isEmpty())
    <p class="text-muted">No items on this quotation.</p>
@endif

@foreach(\App\Models\QuotationItem::TYPES as $type => $title)
    @continue(!$groups->has($type))
    @if($internal)<h5 class="mt-3">{{ $title }}</h5>@else<h3>{{ $title }}</h3>@endif
    <table class="{{ $tableClass }}">
        <thead><tr>
            @foreach($cols[$type] as $c)<th>{{ $c }}</th>@endforeach
            @if($type !== 'visa')
                @if($internal)<th class="text-end num">Cost{{ $type === 'hotel' ? ' /night' : '' }}</th>@endif
                <th class="text-end num">Rate{{ $type === 'hotel' ? ' /night' : '' }}</th>
            @endif
            <th>Notes</th>
            @if($type !== 'visa')
                @if($internal)<th class="text-end num">Total Cost</th>@endif
                <th class="text-end num">{{ $internal ? 'Total Rate' : 'Amount' }}</th>
                @if($internal)<th class="text-end num">Profit</th>@endif
            @endif
        </tr></thead>
        <tbody>
        @foreach($groups[$type] as $i)
            <tr>
                @foreach($cells($i) as $v)<td>{{ $v === null || $v === '' ? '—' : $v }}</td>@endforeach
                @if($type !== 'visa')
                    @if($internal)<td class="text-end num">{{ $n($i->cost) }}</td>@endif
                    <td class="text-end num">{{ $n($i->rate) }}</td>
                @endif
                <td>{{ $i->notes }}</td>
                @if($type !== 'visa')
                    @if($internal)<td class="text-end num">{{ $n($i->total_cost) }}</td>@endif
                    <td class="text-end num">{{ $n($i->total_rate) }}</td>
                    @if($internal)<td class="text-end num" style="color: {{ $i->profit() < 0 ? '#c0392b' : '#1e8449' }}">{{ $n($i->profit()) }}</td>@endif
                @endif
            </tr>
        @endforeach
        </tbody>
    </table>
@endforeach

@if($internal)
    <table class="table table-bordered mt-3" style="max-width:420px;margin-left:auto;">
        <tr><td>Total Cost</td><td class="text-end fw-bold">{{ $n($quotation->total_payable) }}</td></tr>
        <tr><td>Total Rate</td><td class="text-end fw-bold">{{ $n($quotation->total_receivable) }}</td></tr>
        <tr class="table-light"><td><strong>Profit</strong></td>
            <td class="text-end fw-bold" style="color: {{ $quotation->total_income < 0 ? '#c0392b' : '#1e8449' }}">{{ $n($quotation->total_income) }}</td></tr>
    </table>
@else
    <table class="totals">
        <tr class="grand"><td>Total</td><td class="num">{{ $n($quotation->total_receivable) }}</td></tr>
    </table>
@endif
