@extends('pdf.reports._layout', [
    'title' => $title ?? __('Transactions'),
    'period' => $period,
    'metaLines' => array_filter([$context ?? null]),
])

@section('content')
@php
    $totalDebit = collect($rows)->sum('debit');
    $totalCredit = collect($rows)->sum('credit');
    $hasBalance = $showBalance ?? false;
    $isForeign = ($foreignCurrency ?? null) !== null;
    $columnCount = 7 + ($hasBalance ? 1 : 0) + ($isForeign ? 3 : 0);
@endphp
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Account') }}</th>
            <th>{{ __('Name') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
            @if ($hasBalance)
                <th class="num">{{ __('Balance') }}</th>
            @endif
            @if ($isForeign)
                <th class="num">{{ __('Debit') }} ({{ $foreignCurrency }})</th>
                <th class="num">{{ __('Credit') }} ({{ $foreignCurrency }})</th>
                <th class="num">{{ __('Balance') }} ({{ $foreignCurrency }})</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @if ($hasBalance)
            <tr style="background:#f3f4f6;">
                <td colspan="{{ $columnCount - 1 - ($isForeign ? 1 : 0) }}" style="text-align:right; font-weight:bold;">{{ __('Opening Balance') }}</td>
                <td class="num" style="font-weight:bold;">{{ \App\Support\DocumentNumbers::number(($openingBalance ?? 0) / 100, 2) }}</td>
                @if ($isForeign)
                    <td class="num" style="font-weight:bold;">{{ \App\Support\DocumentNumbers::number(($openingForeignBalance ?? 0) / 100, 2) }}</td>
                @endif
            </tr>
        @endif
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row['date'] }}</td>
                <td>{{ $row['entry_no'] }}</td>
                <td>{{ $row['account'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['memo'] }}</td>
                <td class="num">{{ $row['debit'] ? \App\Support\DocumentNumbers::number($row['debit'] / 100, 2) : '' }}</td>
                <td class="num">{{ $row['credit'] ? \App\Support\DocumentNumbers::number($row['credit'] / 100, 2) : '' }}</td>
                @if ($hasBalance)
                    <td class="num">{{ \App\Support\DocumentNumbers::number($row['balance'] / 100, 2) }}</td>
                @endif
                @if ($isForeign)
                    <td class="num">{{ $row['source_debit'] ? \App\Support\DocumentNumbers::number($row['source_debit'] / 100, 2) : '' }}</td>
                    <td class="num">{{ $row['source_credit'] ? \App\Support\DocumentNumbers::number($row['source_credit'] / 100, 2) : '' }}</td>
                    <td class="num">{{ \App\Support\DocumentNumbers::number($row['source_balance'] / 100, 2) }}</td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $columnCount }}" style="text-align:center; color:#6b7280;">{{ __('No transactions match these filters.') }}</td></tr>
        @endforelse
        @if ($hasBalance)
            <tr style="background:#f3f4f6;">
                <td colspan="{{ $columnCount - 1 - ($isForeign ? 1 : 0) }}" style="text-align:right; font-weight:bold;">{{ __('Closing Balance') }}</td>
                <td class="num" style="font-weight:bold;">{{ \App\Support\DocumentNumbers::number(($closingBalance ?? 0) / 100, 2) }}</td>
                @if ($isForeign)
                    <td class="num" style="font-weight:bold;">{{ \App\Support\DocumentNumbers::number(($closingForeignBalance ?? 0) / 100, 2) }}</td>
                @endif
            </tr>
        @endif
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5" style="text-align:right;">{{ __('Totals') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($totalDebit / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($totalCredit / 100, 2) }}</td>
            @if ($hasBalance)
                <td class="num"></td>
            @endif
            @if ($isForeign)
                {{-- Source debit/credit totals aren't shown here — a source-currency
                     sum across a mixed-rate period isn't a meaningful figure the
                     way the closing balance (above) is. --}}
                <td class="num"></td>
                <td class="num"></td>
                <td class="num"></td>
            @endif
        </tr>
    </tfoot>
</table>
@endsection
