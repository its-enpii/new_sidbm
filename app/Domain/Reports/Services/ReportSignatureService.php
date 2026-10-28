<?php

declare(strict_types=1);

namespace App\Domain\Reports\Services;

use App\Domain\Documents\Services\SignatureTemplateService;
use App\Domain\Lending\Models\Loan;
use App\Models\Tenant\OrganizationProfile;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReportSignatureService
{
    private ?SignatureTemplateService $templates;

    public function __construct(
        ?SignatureTemplateService $templates = null,
    ) {
        if ($templates !== null) {
            $this->templates = $templates;
        } else {
            try {
                $this->templates = app(SignatureTemplateService::class);
            } catch (Throwable) {
                $this->templates = null;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function html(string $reportKey, array $context = []): string
    {
        $template = '';
        if (isset($context['template_html']) && is_string($context['template_html'])) {
            $template = $context['template_html'];
        } elseif ($this->templates !== null) {
            try {
                $template = $this->templates->get($reportKey);
            } catch (Throwable) {
                $template = '';
            }
        }

        if (trim($template) === '') {
            return '';
        }

        $clean = preg_replace('/\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $template) ?? $template;
        $clean = preg_replace('/\s+(href|src)\s*=\s*("\s*javascript:[^"]*"|\'\s*javascript:[^\']*\'|javascript:[^\s>]+)/i', '', $clean) ?? $clean;

        $replacements = $this->buildReplacements($context);

        return strtr($clean, $replacements);
    }

    /**
     * Map token dokumen pinjaman legacy ke nilai dinamis dari grup/unit/lembaga.
     * Nilai kosong TIDAK dimasukkan ke map agar tetap literal di template.
     *
     * @return array<string, string>
     */
    public function documentTokenReplacements(Loan $loan): array
    {
        $loan->loadMissing([
            'borrower.group.village.parent',
        ]);

        $group = $loan->borrower?->group;
        $village = $group?->village;
        $district = $village?->parent;

        $context = [];
        $groupRowId = $loan->borrower?->group_row_id ?? $group?->row_id;
        if ($groupRowId !== null) {
            $context['group_row_id'] = $groupRowId;
        }

        if ($group?->name !== null && $group->name !== '') {
            $context['nama_kelompok'] = $group->name;
        }

        $villageRowId = $group?->organization_unit_row_id ?? $village?->row_id;
        if ($villageRowId !== null) {
            $context['village_row_id'] = $villageRowId;
        }

        if ($village?->name !== null && $village->name !== '') {
            $context['desa'] = $village->name;
        }

        if ($district?->name !== null && $district->name !== '') {
            $context['nama_kec'] = $district->name;
        }

        $all = $this->buildReplacements($context);

        $allowedTokens = [
            '{ketua}',
            '{sekretaris}',
            '{bendahara}',
            '{kades}',
            '{sebutan_kades}',
            '{desa}',
            '{nama_kelompok}',
            '{nama_kec}',
            '{kepala_lembaga}',
        ];

        $tokens = [];
        foreach ($allowedTokens as $token) {
            if (isset($all[$token]) && is_string($all[$token]) && trim($all[$token]) !== '') {
                $tokens[$token] = $all[$token];
            }
        }

        return $tokens;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, string>
     */
    private function buildReplacements(array $context): array
    {
        $replacements = [];

        $rawTanggal = $context['tanggal']
            ?? $context['tanggal_kondisi']
            ?? $context['as_of']
            ?? ($context['period']['as_of'] ?? null);

        if ($rawTanggal instanceof DateTimeInterface) {
            $tanggalLatin = CarbonImmutable::instance($rawTanggal)->locale('id')->translatedFormat('j F Y');
        } elseif (is_string($rawTanggal) && trim($rawTanggal) !== '') {
            try {
                $tanggalLatin = CarbonImmutable::parse($rawTanggal)->locale('id')->translatedFormat('j F Y');
            } catch (Throwable) {
                $tanggalLatin = $rawTanggal;
            }
        } else {
            $tanggalLatin = CarbonImmutable::now()->locale('id')->translatedFormat('j F Y');
        }

        $replacements['{tanggal}'] = $tanggalLatin;
        $replacements['{tanggal_kondisi}'] = ! empty($context['tanggal_kondisi'])
            ? (string) $context['tanggal_kondisi']
            : $tanggalLatin;

        $identity = $context['identity'] ?? null;
        $profile = null;
        if (! is_array($identity)) {
            try {
                if (class_exists(\App\Domain\Membership\Models\OrganizationProfile::class)) {
                    $profile = \App\Domain\Membership\Models\OrganizationProfile::query()->first();
                } elseif (class_exists(OrganizationProfile::class)) {
                    $profile = OrganizationProfile::query()->first();
                }
            } catch (Throwable) {
                $profile = null;
            }
        }

        $namaKec = $context['nama_kec']
            ?? (is_array($identity) ? ($identity['district_name'] ?? null) : null)
            ?? ($profile?->district_name ?? null);
        if ($namaKec !== null && $namaKec !== '') {
            $replacements['{nama_kec}'] = (string) $namaKec;
        }

        $kepalaLembaga = $context['kepala_lembaga']
            ?? (is_array($identity) ? ($identity['director_title'] ?? $identity['director_name'] ?? null) : null)
            ?? ($profile?->director_title ?? $profile?->director_name ?? null);
        if ($kepalaLembaga !== null && $kepalaLembaga !== '') {
            $replacements['{kepala_lembaga}'] = (string) $kepalaLembaga;
        }

        $kabagAdmin = $context['kabag_administrasi']
            ?? (is_array($identity) ? ($identity['secretary_title'] ?? $identity['kabag_administrasi'] ?? null) : null);
        if ($kabagAdmin !== null && $kabagAdmin !== '') {
            $replacements['{kabag_administrasi}'] = (string) $kabagAdmin;
        }

        $kabagKeuangan = $context['kabag_keuangan']
            ?? (is_array($identity) ? ($identity['treasurer_title'] ?? $identity['kabag_keuangan'] ?? null) : null);
        if ($kabagKeuangan !== null && $kabagKeuangan !== '') {
            $replacements['{kabag_keuangan}'] = (string) $kabagKeuangan;
        }

        $verifikator = $context['verifikator']
            ?? (is_array($identity) ? ($identity['verifikator'] ?? null) : null);
        if ($verifikator !== null && $verifikator !== '') {
            $replacements['{verifikator}'] = (string) $verifikator;
        }

        $pengawas = $context['pengawas']
            ?? (is_array($identity) ? ($identity['supervisor_name'] ?? null) : null)
            ?? ($profile?->supervisor_name ?? null);
        if ($pengawas !== null && $pengawas !== '') {
            $replacements['{pengawas}'] = (string) $pengawas;
        }

        $ketua = $context['ketua'] ?? null;
        $sekretaris = $context['sekretaris'] ?? null;
        $bendahara = $context['bendahara'] ?? null;
        $namaKelompok = $context['nama_kelompok'] ?? null;
        $villageRowId = $context['village_row_id'] ?? $context['organization_unit_row_id'] ?? null;

        if (! empty($context['group_row_id'])) {
            $groupRowId = (int) $context['group_row_id'];
            try {
                if ($namaKelompok === null || $villageRowId === null) {
                    $group = DB::connection('tenant')
                        ->table('groups')
                        ->where('row_id', $groupRowId)
                        ->first(['name', 'organization_unit_row_id']);
                    if ($group) {
                        $namaKelompok = $namaKelompok ?? $group->name;
                        $villageRowId = $villageRowId ?? $group->organization_unit_row_id;
                    }
                }

                if ($ketua === null || $sekretaris === null || $bendahara === null) {
                    $officers = DB::connection('tenant')
                        ->table('group_officers as go')
                        ->join('members as m', function ($join): void {
                            $join->on('m.tenant_id', '=', 'go.tenant_id')
                                ->on('m.row_id', '=', 'go.member_row_id');
                        })
                        ->join('people as p', function ($join): void {
                            $join->on('p.tenant_id', '=', 'm.tenant_id')
                                ->on('p.row_id', '=', 'm.person_row_id');
                        })
                        ->where('go.group_row_id', $groupRowId)
                        ->whereNull('go.ended_at')
                        ->select(['go.position', 'p.full_name'])
                        ->get();

                    foreach ($officers as $officer) {
                        $pos = strtolower(trim((string) $officer->position));
                        $name = (string) $officer->full_name;
                        if (in_array($pos, ['ketua', 'chief', 'chair'], true) && $ketua === null) {
                            $ketua = $name;
                        } elseif (in_array($pos, ['sekretaris', 'secretary'], true) && $sekretaris === null) {
                            $sekretaris = $name;
                        } elseif (in_array($pos, ['bendahara', 'treasurer'], true) && $bendahara === null) {
                            $bendahara = $name;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        if ($namaKelompok !== null && $namaKelompok !== '') {
            $replacements['{nama_kelompok}'] = (string) $namaKelompok;
        }
        if ($ketua !== null && $ketua !== '') {
            $replacements['{ketua}'] = (string) $ketua;
        }
        if ($sekretaris !== null && $sekretaris !== '') {
            $replacements['{sekretaris}'] = (string) $sekretaris;
        }
        if ($bendahara !== null && $bendahara !== '') {
            $replacements['{bendahara}'] = (string) $bendahara;
        }

        $desa = $context['desa'] ?? null;
        $kades = $context['kades'] ?? null;
        $sebutanKades = $context['sebutan_kades'] ?? null;
        $nip = $context['nip'] ?? null;
        $pangkat = $context['pangkat'] ?? null;
        $sekdes = $context['sekdes'] ?? null;
        $ked = $context['ked'] ?? null;

        if ($villageRowId !== null) {
            try {
                $unit = DB::connection('tenant')
                    ->table('organization_units')
                    ->where('row_id', (int) $villageRowId)
                    ->first();

                if ($unit) {
                    $desa = $desa ?? $unit->name;
                    $kades = $kades ?? ($unit->village_head_name ?? null);
                    $nip = $nip ?? ($unit->village_head_nip ?? null);
                    $sekdes = $sekdes ?? ($unit->village_secretary_name ?? null);
                    $ked = $ked ?? ($unit->village_council_name ?? null);

                    if ($sebutanKades === null && ! empty($unit->village_naming_id)) {
                        $naming = DB::connection('tenant')
                            ->table('village_namings')
                            ->where('row_id', (int) $unit->village_naming_id)
                            ->first(['village_head_name']);
                        if ($naming) {
                            $sebutanKades = $naming->village_head_name;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        if ($desa !== null && $desa !== '') {
            $replacements['{desa}'] = (string) $desa;
        }
        if ($kades !== null && $kades !== '') {
            $replacements['{kades}'] = (string) $kades;
        }
        if ($sebutanKades !== null && $sebutanKades !== '') {
            $replacements['{sebutan_kades}'] = (string) $sebutanKades;
        }
        if ($nip !== null && $nip !== '') {
            $replacements['{nip}'] = (string) $nip;
        }
        if ($pangkat !== null && $pangkat !== '') {
            $replacements['{pangkat}'] = (string) $pangkat;
        }
        if ($sekdes !== null && $sekdes !== '') {
            $replacements['{sekdes}'] = (string) $sekdes;
        }
        if ($ked !== null && $ked !== '') {
            $replacements['{ked}'] = (string) $ked;
        }

        foreach (['nama_anggota', 'nik', 'penjamin'] as $key) {
            if (isset($context[$key]) && is_string($context[$key]) && $context[$key] !== '') {
                $replacements['{'.$key.'}'] = $context[$key];
            }
        }
        foreach (['tanggal_proposal', 'tanggal_waiting', 'tanggal_cair'] as $dateKey) {
            if (! empty($context[$dateKey])) {
                try {
                    $replacements['{'.$dateKey.'}'] = CarbonImmutable::parse($context[$dateKey])
                        ->locale('id')->translatedFormat('j F Y');
                } catch (Throwable) {
                    $replacements['{'.$dateKey.'}'] = (string) $context[$dateKey];
                }
            }
        }

        if (isset($context['replacements']) && is_array($context['replacements'])) {
            foreach ($context['replacements'] as $token => $val) {
                if (is_string($token) && is_string($val)) {
                    $replacements[$token] = $val;
                }
            }
        }

        return $replacements;
    }
}
