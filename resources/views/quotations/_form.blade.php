{{--
    Simple quotation form (client request, Dec 19).
    Master: Quotation Date, Valid Until, Customer.
    Sections: Hotel, Ticket, Visa, Transport, Others — each row has its own
    fields plus Cost / Rate / Notes (Visa: type, date, notes only).
    Hotel Cost / Rate are per room per night: line total = × nights × rooms.
    Summary: Total Cost, Total Rate, Profit (live).
--}}
@php
    $quotation = $quotation ?? null;
    $items = old('items')
        ? collect(old('items'))->values()
        : ($quotation ? $quotation->items->map(fn ($i) => array_merge($i->only([
            'item_type', 'hotel_id', 'room_type', 'nights', 'rooms', 'airline_id', 'flight_no',
            'visa_type_id', 'sector_from', 'sector_to', 'vehicle_id', 'service_id', 'cost', 'rate', 'notes',
        ]), ['visa_date' => optional($i->visa_date)->format('Y-m-d')])) : collect());
    $roomTypes = $hotels->flatMap(fn ($h) => $h->rooms->pluck('room_type'))
        ->merge(['Single', 'Double', 'Triple', 'Quad', 'Quint', 'Sharing'])
        ->filter()->map(fn ($r) => trim($r))->unique(fn ($r) => mb_strtolower($r))->sort()->values();
    $sections = [
        'hotel' => ['title' => 'Hotel', 'icon' => 'fa-hotel'],
        'ticket' => ['title' => 'Ticket', 'icon' => 'fa-plane'],
        'visa' => ['title' => 'Visa', 'icon' => 'fa-passport'],
        'transport' => ['title' => 'Transport', 'icon' => 'fa-bus'],
        'other' => ['title' => 'Others', 'icon' => 'fa-concierge-bell'],
    ];
    $opt = fn ($list, $selected, $label = 'name') => $list->map(fn ($m) => '<option value="' . $m->id . '"' . ((string) $selected === (string) $m->id ? ' selected' : '') . '>' . e($m->{$label}) . '</option>')->implode('');
@endphp

<style>
    .qt-section { border: 1px solid #dee2e6; border-radius: .375rem; margin-bottom: 1rem; }
    .qt-section > .qt-head { display: flex; justify-content: space-between; align-items: center; background: #f6f7f9; padding: .5rem .75rem; border-bottom: 1px solid #dee2e6; }
    .qt-section > .qt-head h5 { margin: 0; font-size: 1rem; }
    .qt-table { margin: 0; }
    .qt-table th { font-size: .78rem; color: #555; font-weight: 600; white-space: nowrap; background: #fff; }
    .qt-table td, .qt-table th { padding: .3rem .4rem; vertical-align: middle; }
    .qt-table .form-control { min-width: 80px; padding: .25rem .4rem; height: auto; font-size: .85rem; }
    .qt-table .num { width: 110px; text-align: right; }
    .qt-table .small-num { width: 75px; text-align: right; }
    .qt-table .line-total { white-space: nowrap; text-align: right; font-size: .82rem; }
    .qt-empty td { color: #999; text-align: center; font-style: italic; }
    .qt-summary { max-width: 420px; margin-left: auto; }
    .qt-summary td { padding: .4rem .75rem; font-size: 1rem; }
    .qt-summary .val { text-align: right; font-weight: 600; }
</style>

<div class="row">
    <div class="col-md-3 mb-3">
        <label class="form-label">Quotation Date <span class="text-danger">*</span></label>
        <input type="date" name="quotation_date" class="form-control" required
               value="{{ old('quotation_date', optional($quotation?->quotation_date)->format('Y-m-d') ?? now()->format('Y-m-d')) }}">
    </div>
    <div class="col-md-3 mb-3">
        <label class="form-label">Valid Until</label>
        <input type="date" name="valid_until" class="form-control"
               value="{{ old('valid_until', optional($quotation?->valid_until)->format('Y-m-d')) }}">
    </div>
    <div class="col-md-6 mb-3">
        <label class="form-label">Customer Name <span class="text-danger">*</span></label>
        <select name="customer_id" class="form-control select2-js" data-plugin-selecttwo required>
            <option value="">-- Select Customer --</option>
            @foreach($customers as $c)
                <option value="{{ $c->id }}" @selected(old('customer_id', $quotation?->customer_id) == $c->id)>{{ $c->name }}{{ $c->code ? ' (' . $c->code . ')' : '' }}</option>
            @endforeach
        </select>
    </div>
</div>

<datalist id="qt-room-types">@foreach($roomTypes as $rt)<option value="{{ $rt }}">@endforeach</datalist>

@foreach($sections as $type => $sec)
<div class="qt-section" data-type="{{ $type }}">
    <div class="qt-head">
        <h5><i class="fa {{ $sec['icon'] }} me-1"></i> {{ $sec['title'] }}</h5>
        <button type="button" class="btn btn-sm btn-primary qt-add" data-type="{{ $type }}"><i class="fa fa-plus"></i> Add {{ $sec['title'] === 'Others' ? 'Service' : $sec['title'] }}</button>
    </div>
    <div class="table-responsive">
        <table class="table table-sm qt-table">
            <thead><tr>
                @switch($type)
                    @case('hotel')<th>Hotel Name</th><th>Room Type</th><th>Nights</th><th>Rooms</th><th>Cost <small class="text-muted">/room/night</small></th><th>Rate <small class="text-muted">/room/night</small></th>@break
                    @case('ticket')<th>Airline</th><th>Flight #</th><th>Cost</th><th>Rate</th>@break
                    @case('visa')<th>Visa Type</th><th>Date</th>@break
                    @case('transport')<th>Sector From</th><th>Sector To</th><th>Vehicle</th><th>Cost</th><th>Rate</th>@break
                    @case('other')<th>Service Type</th><th>Cost</th><th>Rate</th>@break
                @endswitch
                <th>Notes</th>
                @if($type !== 'visa')<th class="text-end">Total Cost</th><th class="text-end">Total Rate</th>@endif
                <th></th>
            </tr></thead>
            <tbody class="qt-rows" data-type="{{ $type }}">
                <tr class="qt-empty"><td colspan="12">No {{ strtolower($sec['title']) }} added.</td></tr>
            </tbody>
        </table>
    </div>
</div>
@endforeach

<table class="table table-bordered qt-summary">
    <tr><td>Total Cost</td><td class="val" id="qt-total-cost">0.00</td></tr>
    <tr><td>Total Rate</td><td class="val" id="qt-total-rate">0.00</td></tr>
    <tr class="table-light"><td><strong>Profit</strong></td><td class="val" id="qt-profit">0.00</td></tr>
</table>

{{-- Row templates: __I__ is replaced with a running index. --}}
@php
    $tpl = [
        'hotel' => '<td><select name="items[__I__][hotel_id]" class="form-control" data-f="hotel_id"><option value="">-- Hotel --</option>' . $opt($hotels, null) . '</select></td>'
            . '<td><input type="text" name="items[__I__][room_type]" class="form-control" list="qt-room-types" data-f="room_type" placeholder="e.g. Quad"></td>'
            . '<td><input type="number" min="0" step="1" name="items[__I__][nights]" class="form-control small-num qt-calc" data-f="nights"></td>'
            . '<td><input type="number" min="0" step="1" name="items[__I__][rooms]" class="form-control small-num qt-calc" data-f="rooms"></td>',
        'ticket' => '<td><select name="items[__I__][airline_id]" class="form-control" data-f="airline_id"><option value="">-- Airline --</option>' . $opt($airlines, null) . '</select></td>'
            . '<td><input type="text" name="items[__I__][flight_no]" class="form-control" data-f="flight_no" placeholder="e.g. PK-741"></td>',
        'visa' => '<td><select name="items[__I__][visa_type_id]" class="form-control" data-f="visa_type_id"><option value="">-- Visa Type --</option>' . $opt($visaTypes, null) . '</select></td>'
            . '<td><input type="date" name="items[__I__][visa_date]" class="form-control" data-f="visa_date"></td>',
        'transport' => '<td><input type="text" name="items[__I__][sector_from]" class="form-control" data-f="sector_from" placeholder="From"></td>'
            . '<td><input type="text" name="items[__I__][sector_to]" class="form-control" data-f="sector_to" placeholder="To"></td>'
            . '<td><select name="items[__I__][vehicle_id]" class="form-control" data-f="vehicle_id"><option value="">-- Vehicle --</option>' . $opt($vehicles, null) . '</select></td>',
        'other' => '<td><select name="items[__I__][service_id]" class="form-control" data-f="service_id"><option value="">-- Service --</option>' . $opt($services, null) . '</select></td>',
    ];
    $money = '<td><input type="number" min="0" step="0.01" name="items[__I__][cost]" class="form-control num qt-calc" data-f="cost"></td>'
        . '<td><input type="number" min="0" step="0.01" name="items[__I__][rate]" class="form-control num qt-calc" data-f="rate"></td>';
    $notes = '<td><input type="text" name="items[__I__][notes]" class="form-control" data-f="notes"></td>';
    $totals = '<td class="line-total qt-line-cost">0.00</td><td class="line-total qt-line-rate">0.00</td>';
    $remove = '<td><button type="button" class="btn btn-sm btn-outline-danger qt-remove" title="Remove"><i class="fa fa-times"></i></button></td>';
    $rowTpl = [];
    foreach ($tpl as $t => $cells) {
        // the hidden type input sits inside the first cell (an <input> directly in a <tr> is invalid HTML)
        $cells = preg_replace('/^<td>/', '<td><input type="hidden" name="items[__I__][item_type]" value="' . $t . '">', $cells);
        $rowTpl[$t] = '<tr class="qt-row" data-type="' . $t . '">'
            . $cells . ($t === 'visa' ? '' : $money) . $notes . ($t === 'visa' ? '' : $totals) . $remove . '</tr>';
    }
@endphp

<script>
(function () {
    var TPL = @json($rowTpl);
    var EXISTING = @json($items->values());
    var idx = 0;

    function fmt(n) { return (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function num(row, f) { var el = row.querySelector('[data-f="' + f + '"]'); return el ? (parseFloat(el.value) || 0) : 0; }

    function qty(row) {
        if (row.dataset.type !== 'hotel') return 1;
        return Math.max(1, Math.floor(num(row, 'nights'))) * Math.max(1, Math.floor(num(row, 'rooms')));
    }

    function recalc() {
        var tc = 0, tr = 0;
        document.querySelectorAll('.qt-row').forEach(function (row) {
            if (row.dataset.type === 'visa') return;
            var q = qty(row), c = num(row, 'cost') * q, r = num(row, 'rate') * q;
            row.querySelector('.qt-line-cost').textContent = fmt(c);
            row.querySelector('.qt-line-rate').textContent = fmt(r);
            tc += c; tr += r;
        });
        var p = tr - tc;
        document.getElementById('qt-total-cost').textContent = fmt(tc);
        document.getElementById('qt-total-rate').textContent = fmt(tr);
        var pe = document.getElementById('qt-profit');
        pe.textContent = fmt(p);
        pe.style.color = p < 0 ? '#c0392b' : '#1e8449';
        document.querySelectorAll('.qt-rows').forEach(function (tb) {
            var empty = tb.querySelector('.qt-empty');
            empty.style.display = tb.querySelector('.qt-row') ? 'none' : '';
        });
    }

    function addRow(type, data) {
        var tbody = document.querySelector('.qt-rows[data-type="' + type + '"]');
        var holder = document.createElement('tbody');
        holder.innerHTML = TPL[type].replace(/__I__/g, String(idx++));
        var row = holder.firstElementChild;
        if (data) {
            row.querySelectorAll('[data-f]').forEach(function (el) {
                var v = data[el.dataset.f];
                if (v !== null && v !== undefined) el.value = v;
            });
        }
        tbody.appendChild(row);
        recalc();
        return row;
    }

    document.addEventListener('click', function (e) {
        var add = e.target.closest('.qt-add');
        if (add) {
            var row = addRow(add.dataset.type);
            var first = row.querySelector('select, input[type="text"], input[type="date"]');
            if (first) first.focus();
        }
        var rm = e.target.closest('.qt-remove');
        if (rm) { rm.closest('tr').remove(); recalc(); }
    });
    document.addEventListener('input', function (e) { if (e.target.classList.contains('qt-calc')) recalc(); });

    EXISTING.forEach(function (it) { if (TPL[it.item_type]) addRow(it.item_type, it); });
    recalc();
})();
</script>
