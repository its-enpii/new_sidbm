@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
        .num { text-align: right; white-space: nowrap; }
    </style>

    @foreach ($products as $idx => $prod)
        @if ($idx > 0)
            <div class="break"></div>
        @endif

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td colspan="3" align="center">
                    <div style="font-size: 18px;">
                        <b>DAFTAR PROPOSAL PINJAMAN {{ strtoupper($prod['product_name']) }}</b>
                    </div>
                    <div style="font-size: 16px;">
                        <b>{{ strtoupper($period_label) }}</b>
                    </div>
                </td>
            </tr>
            <tr><td colspan="3" height="5"></td></tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
            <thead>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b" height="20" width="5%">No</th>
                    <th class="t l b" width="25%">Kelompok - Loan ID.</th>
                    <th class="t l b" width="22%">Alamat</th>
                    <th class="t l b" width="12%">Tgl Pengajuan</th>
                    <th class="t l b" width="10%">Tempo</th>
                    <th class="t l b" width="13%">Pengajuan</th>
                    <th class="t l b r" width="13%">Status</th>
                </tr>
            </thead>

            <tbody>
                @php $nomor = 1; @endphp
                @foreach ($prod['villages'] as $village)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="7" align="left" height="15">
                            {{ $village['village_code'] }}. {{ $village['village_name'] }}
                        </td>
                    </tr>
                    @foreach ($village['loans'] as $loan)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b" align="left">{{ $loan['group_name'] }} - {{ $loan['loan_id'] }}</td>
                            <td class="t l b" align="left">{{ $loan['address'] }}</td>
                            <td class="t l b" align="center">{{ $loan['proposed_at'] ? date('d/m/y', strtotime($loan['proposed_at'])) : '' }}</td>
                            <td class="t l b" align="center">{{ $loan['tempo_label'] }}</td>
                            <td class="t l b num">{{ number_format($loan['pengajuan'], 2) }}</td>
                            <td class="t l b r" align="center">{{ $loan['status_label'] }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="5" align="left" height="15">Jumlah {{ $village['village_name'] }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['pengajuan'], 2) }}</td>
                        <td class="t l b r"></td>
                    </tr>
                @endforeach

                <tr>
                    <td colspan="7" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
                                <td class="t l b r" height="15" width="55%" align="center">J U M L A H</td>
                                <td class="t l b r" width="45%" align="right">{{ number_format($prod['totals']['pengajuan'], 2) }}</td>
                            </tr>
                        </table>
                        <div style="margin-top: 16px;"></div>
                        {!! $tanda_tangan ?? '' !!}
                    </td>
                </tr>
            </tbody>
        </table>
    @endforeach
@endsection
