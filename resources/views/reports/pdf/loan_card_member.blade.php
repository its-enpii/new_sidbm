@php
    $legalName = strtoupper($identity['legal_name'] ?? $identity['short_name'] ?? config('app.name'));
    $district = $identity['district_name'] ?? '';
    $phone = $identity['phone'] ?? '';
    $logoUrl = $identity['logo_url'] ?? null;

    $rows = $rows ?? [];
    $memberRows = $member_rows ?? [];
    $scheduleRows = $schedule_rows ?? [];
    $member = $member ?? [];
    $memberPhone = (string) ($member['phone'] ?? '');

    $barisAngsuran = max(1, (int) ceil(count($scheduleRows) / 2));
    $rowCount = count($memberRows);
    $rowspan = $rowCount > 16 ? $rowCount + 3 : 19;
    $targetNumber = request()->query('ke') ? (int) request()->query('ke') : null;

    $chairPerson = '';
    foreach ($committee ?? [] as $c) {
        if (stripos($c['position'] ?? '', 'ketua') !== false) {
            $chairPerson = $c['name'] ?? '';
            break;
        }
    }
    if ($chairPerson === '' && ! empty($committee[0]['name'])) {
        $chairPerson = $committee[0]['name'];
    }

    $interestRate = (float) ($loan['interest_rate'] ?? 0);
    $termMonths = max(1, (int) ($loan['term_months'] ?? 1));
    $firstSchedule = $scheduleRows[0] ?? null;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Kartu Angsuran Anggota #{{ $loan['id'] }}</title>
    <style>
        * { font-family: Arial, Helvetica, sans-serif; }
        html { margin-bottom: 100px; }
        ul, ol { margin-left: -10px; page-break-inside: auto !important; }
        table tr th, table tr td { padding: 2px 4px; }
        table tr th { font-size: 12px; }
        .l { border-left: 1px solid #000; }
        .t { border-top: 1px solid #000; }
        .r { border-right: 1px solid #000; }
        .b { border-bottom: 1px solid #000; }
        .invisible-text { opacity: 0; }
        .visible-text { opacity: 1; }
    </style>
</head>
<body onload="window.print()">
    <main style="position: relative; font-size: 12px;">
        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 10px;">
            <tr>
                <td rowspan="7" align="center" width="400">
                    <div style="font-size: 14px; font-weight: bold;">
                        {{ $legalName }} {{ $district }}
                    </div>
                    <div>{{ $identity['address'] ?? '' }}</div>
                    <div>Telp. {{ $phone }}</div>
                    <div style="margin-top: 8px;">
                        @if (! empty($logoUrl))
                            <img src="{{ $logoUrl }}" height="40" alt="{{ $member['member_number'] ?? $loan['id'] }}">
                        @endif
                        @if (! empty($barcode))
                            <img width="150" height="40" src="data:image/png;base64,{{ $barcode }}" alt="{{ $member['member_number'] ?? $loan['id'] }}">
                        @endif
                    </div>
                    <div style="font-size: 14px;">{{ $loan['loan_number'] ?? ('PINJ-' . $loan['id']) }}</div>
                </td>
                <td width="150">Jenis Piutang</td>
                <td width="5" align="center">:</td>
                <td width="200">{{ strtoupper($loan['product_code'] ?? $loan['product_name'] ?? '-') }}</td>
                <td width="150">Loan Id.</td>
                <td width="5" align="center">:</td>
                <td width="200">{{ $loan['id'] }}</td>
            </tr>
            <tr>
                <td>Nama Kelompok</td>
                <td align="center">:</td>
                <td style="font-weight: bold;" colspan="4">{{ $loan['group_name'] ?? '-' }}</td>
            </tr>
            <tr>
                <td>Alamat</td>
                <td align="center">:</td>
                <td colspan="4">{{ $loan['group_address'] ?? $loan['village_name'] ?? '-' }}</td>
            </tr>
            <tr>
                <td>Telpon/SMS</td>
                <td align="center">:</td>
                <td>{{ $memberPhone ?: '-' }}</td>
                <td>Pemanfaat</td>
                <td align="center">:</td>
                <td style="font-weight: bold;">{{ $member['name'] ?? '-' }}</td>
            </tr>
            <tr>
                <td>Tgl Cair</td>
                <td align="center">:</td>
                <td>{{ $loan['disbursed_at'] ? \Carbon\CarbonImmutable::parse($loan['disbursed_at'])->translatedFormat('d F Y') : '-' }}</td>
                <td>Jangka</td>
                <td align="center">:</td>
                <td>{{ $termMonths }} Bulan</td>
            </tr>
            <tr>
                <td>Alokasi</td>
                <td align="center">:</td>
                <td>{{ number_format((float) ($member['allocated_amount'] ?? 0), 2) }}</td>
                <td>Jasa</td>
                <td align="center">:</td>
                <td>{{ number_format($interestRate / $termMonths, 2) }}%</td>
            </tr>
            <tr>
                <td>Angsuran</td>
                <td align="center">:</td>
                <td>{{ number_format((float) (($firstSchedule['principal_due'] ?? 0) + ($firstSchedule['interest_due'] ?? 0)), 2) }} / Bulan</td>
                <td colspan="3">
                    Angsuran pada tanggal {{ $firstSchedule && $firstSchedule['due_date'] ? \Carbon\CarbonImmutable::parse($firstSchedule['due_date'])->format('d') : '-' }}
                </td>
            </tr>
            <tr>
                <td colspan="7" class="b t" style="font-weight: bold; font-size: 24px;" align="center">
                    KARTU ANGSURAN ANGGOTA
                </td>
            </tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td width="5%">&nbsp;</td>
                <td colspan="9" style="font-weight: bold;" height="30">TABEL KEWAJIBAN PEMBAYARAN ANGSURAN</td>
                <td width="5%">&nbsp;</td>
            </tr>
            <tr style="font-weight: bold;">
                <th rowspan="{{ $barisAngsuran + 1 }}">&nbsp;</th>
                <th height="30" class="l t b" align="center">Ke</th>
                <th class="l t b" align="center">Tanggal</th>
                <th class="l t b" align="center">Pokok</th>
                <th class="l t b r" align="center">Jasa</th>
                <th>&nbsp;</th>
                <th class="l t b" align="center">Ke</th>
                <th class="l t b" align="center">Tanggal</th>
                <th class="l t b" align="center">Pokok</th>
                <th class="l t b r" align="center">Jasa</th>
                <th rowspan="{{ $barisAngsuran + 1 }}">&nbsp;</th>
            </tr>

            @for ($j = 1; $j <= $barisAngsuran; $j++)
                @php
                    $left = $scheduleRows[$j - 1] ?? null;
                    $right = $scheduleRows[$j - 1 + $barisAngsuran] ?? null;
                    $bClass = $j == $barisAngsuran ? 'b' : '';
                @endphp
                <tr>
                    <td class="l {{ $bClass }}" align="center">{{ $left['installment_number'] ?? '' }}</td>
                    <td class="l {{ $bClass }}" align="center">{{ ! empty($left['due_date']) ? \Carbon\CarbonImmutable::parse($left['due_date'])->translatedFormat('d F Y') : '' }}</td>
                    <td class="l {{ $bClass }}" align="right">{{ $left ? number_format((float) $left['principal_due'], 2) : '' }}</td>
                    <td class="l {{ $bClass }} r" align="right">{{ $left ? number_format((float) $left['interest_due'], 2) : '' }}</td>
                    <td>&nbsp;</td>
                    <td class="l {{ $bClass }}" align="center">{{ $right['installment_number'] ?? '' }}</td>
                    <td class="l {{ $bClass }}" align="center">{{ ! empty($right['due_date']) ? \Carbon\CarbonImmutable::parse($right['due_date'])->translatedFormat('d F Y') : '' }}</td>
                    <td class="l {{ $bClass }}" align="right">{{ $right ? number_format((float) $right['principal_due'], 2) : '' }}</td>
                    <td class="l {{ $bClass }} r" align="right">{{ $right ? number_format((float) $right['interest_due'], 2) : '' }}</td>
                </tr>
            @endfor
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td width="5%" rowspan="{{ $rowspan }}">&nbsp;</td>
                <td width="90%" colspan="9" style="font-weight: bold;" height="30">REALISASI PEMBAYARAN ANGSURAN</td>
                <td width="5%" rowspan="{{ $rowspan }}">&nbsp;</td>
            </tr>
            <tr>
                <th width="3%" class="l t b" rowspan="2">No</th>
                <th width="10%" class="l t b" rowspan="2">Tanggal</th>
                <th width="22%" class="l t" colspan="2">Pokok</th>
                <th width="22%" class="l t" colspan="2">Jasa</th>
                <th width="22%" class="l t" colspan="2">Saldo Piutang</th>
                <th width="11%" class="l t r b" rowspan="2">Sign</th>
            </tr>
            <tr>
                <th width="12%" class="l b t">Dibayar</th>
                <th width="10%" class="l b t">Tunggakan</th>
                <th width="12%" class="l b t">Dibayar</th>
                <th width="10%" class="l b t">Tunggakan</th>
                <th width="11%" class="l b t">Pokok</th>
                <th width="11%" class="l b t">Jasa</th>
            </tr>

            @php $paidCount = 0; @endphp
            @foreach ($memberRows as $r)
                @if (($r['principal_paid'] + $r['interest_paid']) > 0)
                    @php
                        $paidCount++;
                        $nomor = $paidCount;
                        $bClass = ($nomor + 3 == $rowspan) ? 'b' : '';
                        $visibility = '';
                        if ($targetNumber !== null) {
                            $visibility = ((int) $r['installment_number'] === $targetNumber) ? 'visible-text' : 'invisible-text';
                        }
                    @endphp
                    <tr class="{{ $visibility }}">
                        <td class="l {{ $bClass }}" align="center">{{ $nomor }}</td>
                        <td class="l {{ $bClass }}" align="center">{{ $r['due_date'] ? \Carbon\CarbonImmutable::parse($r['due_date'])->translatedFormat('d F Y') : '-' }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['principal_paid'], 2) }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['principal_remaining'], 2) }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['interest_paid'], 2) }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['interest_remaining'], 2) }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['principal_remaining'], 2) }}</td>
                        <td class="l {{ $bClass }}" align="right">{{ number_format((float) $r['interest_remaining'], 2) }}</td>
                        <td class="l {{ $bClass }} r" align="center">TRX-{{ $r['installment_number'] }}</td>
                    </tr>
                @endif
            @endforeach

            @if ($paidCount < 16)
                @for ($i = 1; $i <= 16 - $paidCount; $i++)
                    @php $bClass = ($i == 16 - $paidCount) ? 'b' : ''; @endphp
                    <tr>
                        <td class="l {{ $bClass }}" align="center">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="center">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }}" align="right">&nbsp;</td>
                        <td class="l {{ $bClass }} r" align="center">&nbsp;</td>
                    </tr>
                @endfor
            @endif
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td width="5%" rowspan="5">&nbsp;</td>
                <td colspan="3" style="font-weight: bold;" height="30">&nbsp;</td>
                <td width="5%" rowspan="5">&nbsp;</td>
            </tr>
            <tr>
                <td width="350" rowspan="3">
                    <div>Lembar 1 : Untuk Kelompok</div>
                    <div>Lembar 2 : Arsip Lembaga</div>
                </td>
                <td style="font-weight: bold; font-size: 12px;" width="350" align="center">Ketua Kelompok</td>
                <td style="font-weight: bold; font-size: 12px;" width="350" align="center">Anggota Pemanfaat</td>
            </tr>
            <tr>
                <td colspan="2" height="50"></td>
            </tr>
            <tr style="font-weight: bold; font-size: 12px; text-transform: uppercase;">
                <td width="350" align="center">{{ $chairPerson ?: ($loan['group_name'] ?? 'KETUA') }}</td>
                <td width="350" align="center">{{ $member['name'] ?? '-' }}</td>
            </tr>
            <tr>
                <td colspan="3" style="font-weight: bold;" height="10">&nbsp;</td>
            </tr>
            <tr>
                <td colspan="4">
                    <ol>
                        <b>Perhatian:</b>
                        <li>Bayarlah angsuran tepat waktu sesuai dengan jadwal diatas</li>
                        <li>Untuk memudahkan pelayanan, bawalah kartu ini dan slip pembayaran terakhir setiap melakukan angsuran</li>
                        <li>Jagalah keutuhan kartu dan tidak melipatnya, jika hilang segera lapor {{ $legalName }}</li>
                        <li>Jika lembar ini tidak mencukupi, cetak pada lembar baliknya dengan dibubuhi stempel {{ $legalName }}</li>
                    </ol>
                </td>
                <td>
                    <div style="display: flex; height: 100%; justify-content: center; align-items: center;">
                        @if (! empty($qr_code))
                            <img src="data:image/png;base64,{{ $qr_code }}" width="48" height="48" alt="QR {{ $loan['id'] }}">
                        @endif
                    </div>
                </td>
            </tr>
        </table>
    </main>
</body>
</html>
