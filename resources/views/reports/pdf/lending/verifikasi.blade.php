@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
        .num { text-align: right; white-space: nowrap; }
    </style>

    @php $firstShown = true; @endphp
    @foreach ($products as $idx => $prod)
        @if (! $firstShown)
            <div class="break"></div>
        @endif
        @php $firstShown = false; @endphp

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td colspan="3" align="center">
                    <div style="font-size: 18px;">
                        <b>DAFTAR PINJAMAN VERIFIKASI {{ strtoupper($prod['product_name']) }}</b>
                    </div>
                    <div style="font-size: 16px;">
                        <b>{{ strtoupper($sub_judul) }}</b>
                    </div>
                </td>
            </tr>
            <tr>
                <td colspan="3" height="5"></td>
            </tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
            <thead>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b" height="20" width="5%">No</th>
                    <th class="t l b" width="45%">Kelompok - Loan ID.</th>
                    <th class="t l b" width="10%">Anggota</th>
                    <th class="t l b" width="15%">Tgl Verifikasi</th>
                    <th class="t l b" width="10%">Tempo</th>
                    <th class="t l b r" width="15%">Rekom Verifikator</th>
                </tr>
            </thead>

            <tbody>
                @foreach ($prod['villages'] as $village)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="6" align="left" height="15">
                            {{ $village['village_code'] }}. {{ $village['village_name'] }}
                        </td>
                    </tr>
                    @php $nomor = 1; @endphp
                    @foreach ($village['loans'] as $loan)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b" align="left">{{ $loan['group_name'] }} [{{ $loan['ketua'] }}] - {{ $loan['loan_id'] }}</td>
                            <td class="t l b" align="center">{{ $loan['members_count'] }}</td>
                            <td class="t l b" align="center">{{ $loan['verified_at'] ? date('d/m/y', strtotime($loan['verified_at'])) : '' }}</td>
                            <td class="t l b" align="center">{{ $loan['tempo_label'] }}</td>
                            <td class="t l b r" align="right">{{ $loan['rekom_verifikator'] }}</td>
                        </tr>
                    @endforeach

                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="5">Jumlah {{ $village['village_name'] }}</td>
                        <td class="t l b r" align="right">{{ number_format($village['subtotal']['verifikasi']) }}</td>
                    </tr>
                @endforeach

                <tr>
                    <td colspan="6" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;" class="t l b r">
                                <td height="15" colspan="5" align="center">J U M L A H</td>
                                <td align="right" width="9%">{{ number_format($prod['totals']['verifikasi']) }}</td>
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
