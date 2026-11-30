@extends('layouts.app')

@section('title', 'Import Customers')

@section('content')
<div class="row">
    <div class="col-12">
        <section class="card">
            <header class="card-header" style="display:flex;justify-content:space-between;align-items:center;">
                <h2 class="card-title">Import Customers (Excel / CSV)</h2>
                <a href="{{ route('customers.index') }}" class="btn btn-default"><i class="fas fa-arrow-left"></i> Back to Customers</a>
            </header>
            <div class="card-body">
                @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
                @if ($errors->any())
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
                @endif

                @if($r = session('import_result'))
                    <div class="alert {{ $r['created'] ? 'alert-success' : 'alert-warning' }}">
                        <strong>{{ $r['created'] }}</strong> of {{ $r['total'] }} customer(s) imported.
                        @if(count($r['skipped'])) <strong>{{ count($r['skipped']) }}</strong> skipped (see below). @endif
                    </div>
                    @if(count($r['skipped']))
                        <div class="table-responsive mb-4">
                            <table class="table table-sm table-bordered">
                                <thead class="table-light"><tr><th>Row</th><th>Customer</th><th>Reason skipped</th></tr></thead>
                                <tbody>
                                @foreach($r['skipped'] as $s)
                                    <tr><td>{{ $s['row'] }}</td><td>{{ $s['name'] }}</td><td class="text-danger">{{ $s['reason'] }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif

                <form action="{{ route('customers.import.store') }}" method="POST" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label">Excel (.xlsx / .xls) or CSV file</label>
                        <input type="file" name="file" class="form-control" accept=".xlsx,.xls,.csv" required>
                    </div>
                    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i class="fas fa-upload"></i> Import</button></div>
                    <div class="col-md-3"><a class="btn btn-default w-100" href="{{ route('customers.import.template') }}"><i class="fas fa-download"></i> Download template</a></div>
                </form>

                <h5>How the file is read</h5>
                <ul class="small">
                    <li>The first row with a <strong>Name</strong> (or <strong>Customer Name</strong>) heading is the header. Other columns are optional and can be in any order:
                        <em>Code, Type, Phone, Email, Address, Contact Person, CNIC / Passport, Opening Balance, Credit Limit, Credit Days</em>.</li>
                    <li><strong>Type</strong>: Individual, Corporate, Industrial, Travel Agent, Walking. Instead of a Type column you can put a heading row
                        (just "Corporate", "Travel Agent" …) above each group, as in your existing customer list.</li>
                    <li><strong>Code</strong> is kept as given. Leave it blank to get an automatic code (CUS-0001 …).
                        A code that already exists is skipped, so uploading the same file again does not create duplicates.</li>
                    <li>Each imported customer gets its receivable account in the Chart of Accounts, the same as <em>Add Customer</em>.</li>
                </ul>
            </div>
        </section>
    </div>
</div>
@endsection
