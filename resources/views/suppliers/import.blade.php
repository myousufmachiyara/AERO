@extends('layouts.app')

@section('title', 'Import Suppliers')

@section('content')
<div class="row">
    <div class="col-12">
        <section class="card">
            <header class="card-header" style="display:flex;justify-content:space-between;align-items:center;">
                <h2 class="card-title">Import Suppliers / Vendors (Excel / CSV)</h2>
                <a href="{{ route('suppliers.index') }}" class="btn btn-default"><i class="fas fa-arrow-left"></i> Back to Suppliers</a>
            </header>
            <div class="card-body">
                @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
                @if ($errors->any())
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
                @endif

                @if($r = session('import_result'))
                    <div class="alert {{ $r['created'] ? 'alert-success' : 'alert-warning' }}">
                        <strong>{{ $r['created'] }}</strong> of {{ $r['total'] }} supplier(s) imported.
                        Also added: {{ $r['masters']['airline'] }} airline(s), {{ $r['masters']['hotel'] }} hotel(s),
                        {{ $r['masters']['transport'] }} vehicle(s), {{ $r['masters']['general'] }} service(s).
                        @if(count($r['skipped'])) <strong>{{ count($r['skipped']) }}</strong> skipped. @endif
                    </div>
                    @if(count($r['skipped']))
                        <h6>Skipped</h6>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered">
                                <thead class="table-light"><tr><th>Row</th><th>Supplier</th><th>Reason</th></tr></thead>
                                <tbody>@foreach($r['skipped'] as $s)<tr><td>{{ $s['row'] }}</td><td>{{ $s['name'] }}</td><td class="text-danger">{{ $s['reason'] }}</td></tr>@endforeach</tbody>
                            </table>
                        </div>
                    @endif
                    @if(count($r['notes']))
                        <h6>Imported, with a note</h6>
                        <div class="table-responsive mb-4">
                            <table class="table table-sm table-bordered">
                                <thead class="table-light"><tr><th>Row</th><th>Supplier</th><th>Note</th></tr></thead>
                                <tbody>@foreach($r['notes'] as $s)<tr><td>{{ $s['row'] }}</td><td>{{ $s['name'] }}</td><td class="text-muted">{{ $s['note'] }}</td></tr>@endforeach</tbody>
                            </table>
                        </div>
                    @endif
                @endif

                <form action="{{ route('suppliers.import.store') }}" method="POST" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label">Excel (.xlsx / .xls) or CSV file</label>
                        <input type="file" name="file" class="form-control" accept=".xlsx,.xls,.csv" required>
                    </div>
                    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i class="fas fa-upload"></i> Import</button></div>
                    <div class="col-md-3"><a class="btn btn-default w-100" href="{{ route('suppliers.import.template') }}"><i class="fas fa-download"></i> Download template</a></div>
                </form>

                <h5>How the file is read</h5>
                <ul class="small">
                    <li>Columns (any order, only <strong>Name</strong> is required): <em>Code, Name, Category, Ticket Prefix, Phone, Email, Address, Contact Person, Opening Balance, Credit Limit, Credit Days</em>.
                        Instead of a Category column you can use heading rows like <strong>Vendor Category : HOTEL</strong>.</li>
                    <li>Categories: <strong>Airline, Hotel, Transport, Visa, General</strong>. Each row becomes a supplier with its payable account, and is also added to the matching list:
                        Airline → Airlines (needs the 3-digit <strong>Ticket Prefix</strong>, e.g. 214 for PK), Hotel → Hotels, Transport → Vehicles, General → Services. Visa → supplier only.</li>
                    <li>Supplier codes get a category prefix (<strong>AIR-PK, HTL-001, TRN-1, VIS-001, GEN-1</strong>), because the numbering restarts in each category.
                        A code that already exists is skipped, so uploading the same file again does not create duplicates.</li>
                </ul>
            </div>
        </section>
    </div>
</div>
@endsection
