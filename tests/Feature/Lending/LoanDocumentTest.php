<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Documents\Services\SignatureTemplateService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Models\LoanCommittee;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Lending\Models\LoanPayment;
use App\Domain\Lending\Models\LoanPaymentAllocation;
use App\Domain\Lending\Models\LoanStatusHistory;
use App\Domain\Lending\Services\Reports\LoanDocumentService;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupOfficer;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\MemberBusiness;
use App\Domain\Membership\Models\MemberGuarantor;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Membership\Models\Person;
use App\Models\Tenant\BusinessType;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanDocumentTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    private OrganizationUnit $village;

    private int $productId;

    private int $memberId;

    private int $loanId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Dokumen',
            'email' => 'loan-doc@example.test',
            'username' => 'loan_doc_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'Koperasi Maju Bersama',
            'short_name' => 'KMB',
            'address' => 'Jl. Raya No. 1, Kota Test',
            'phone' => '08123456789',
            'email' => 'info@kmb.test',
        ]);

        $this->village = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Makmur',
            'type' => 'village',
            'is_active' => true,
        ]);
        $district = OrganizationUnit::query()->create([
            'id' => 2,
            'code' => 'K001',
            'name' => 'Kecamatan Sentosa',
            'type' => 'district',
            'parent_row_id' => null,
            'is_active' => true,
        ]);
        $this->village->parent_row_id = $district->row_id;
        $this->village->save();

        $this->group = Group::query()->create([
            'code' => 'KLP-001',
            'name' => 'Kelompok Tani Maju',
            'status' => 'active',
            'organization_unit_row_id' => 1,
            'address' => 'Dusun Krajan RT 02',
        ]);

        $person = Person::query()->create([
            'public_id' => (string) Str::ulid(),
            'full_name' => 'Budi Santoso',
            'national_identity_number' => '3201234567890001',
            'gender' => 'm',
        ]);
        $guarantorPerson = Person::query()->create([
            'public_id' => (string) Str::ulid(),
            'full_name' => 'Siti Aminah',
            'national_identity_number' => '3201234567890002',
            'gender' => 'f',
        ]);
        $member = Member::query()->create([
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => 1,
            'member_number' => 'AGT-001',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);
        MemberGuarantor::query()->create([
            'member_row_id' => $member->row_id,
            'guarantor_person_row_id' => $guarantorPerson->row_id,
            'relationship_type' => 'family',
            'valid_from' => '2026-01-01',
        ]);
        $this->memberId = (int) $member->row_id;

        GroupOfficer::query()->create([
            'group_row_id' => $this->group->row_id,
            'member_row_id' => $this->memberId,
            'position' => 'chair',
            'started_at' => '2026-01-01',
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');
        $this->loanId = 1;
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_resolve_throws_for_unknown_document(): void
    {
        $service = app(LoanDocumentService::class);

        $this->expectException(\DomainException::class);
        $service->resolve('unknown_document');
    }

    public function test_resolve_returns_meta_for_each_document(): void
    {
        $service = app(LoanDocumentService::class);
        $keys = ['cover_proposal', 'pengajuan_kredit', 'profil_kelompok', 'susunan_pengurus', 'daftar_pemanfaat', 'pernyataan_tanggung_renteng', 'check', 'anggota', 'ktp', 'catatan_bimbingan', 'rekomendasi_kredit', 'ba_musyawarah', 'surat_verifikasi', 'surat_kelayakan', 'form_verifikasi', 'form_verifikasi_anggota', 'daftar_hadir_verifikasi', 'cover_pencairan', 'spk', 'berita_acara_pencairan', 'ba_pendanaan', 'rencana_angsuran', 'kartu_angsuran_anggota', 'pemberitahuan_desa', 'peserta_asuransi', 'tanda_terima', 'kuitansi_pencairan', 'kuitansi_anggota', 'tagihan', 'surat_ahli_waris', 'surat_kuasa', 'tanggung_renteng_kematian', 'iptw', 'rekening_koran', 'pernyataan_peminjam', 'daftar_hadir_pencairan', 'spk_restrukturisasi', 'daftar_pemanfaat_v2'];

        foreach ($keys as $key) {
            $meta = $service->resolve($key);
            self::assertSame($key, $meta['key']);
            self::assertNotEmpty($meta['view']);
            self::assertContains($meta['orientation'], ['portrait', 'landscape']);
            self::assertContains($meta['stage'], ['proposal', 'verification', 'disbursement']);
        }
    }

    public function test_token_replacer_builds_complete_map_for_active_loan(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $tokens = $service->tokenReplacer($loan);

        // Lembaga tokens harus terisi (OrganizationProfile diisi di setUp)
        self::assertSame('Koperasi Maju Bersama', $tokens['{nama_lembaga}']);
        self::assertSame('KMB', $tokens['{nama_singkat}']);
        self::assertStringContainsString('Jl. Raya No. 1', $tokens['{alamat_lembaga}']);
        self::assertSame('08123456789', $tokens['{telepon_lembaga}']);

        // Kelompok tokens
        self::assertSame('Kelompok Tani Maju', $tokens['{nama_kelompok}']);
        self::assertSame('KLP-001', $tokens['{kd_kelompok}']);
        self::assertSame('Desa Makmur', $tokens['{desa}']);
        self::assertSame('Kecamatan Sentosa', $tokens['{kecamatan}']);

        // Pinjaman tokens
        self::assertSame($loan->loan_number, $tokens['{no_pinjaman}']);
        self::assertStringContainsString('SPP', $tokens['{produk}']);
        self::assertStringContainsString('Rp', $tokens['{alokasi}']);
        self::assertSame('12 bulan', $tokens['{jangka}']);

        // Pemanfaat tokens (anggota pertama)
        self::assertSame('Budi Santoso', $tokens['{pemanfaat_nama}']);
        self::assertSame('3201234567890001', $tokens['{pemanfaat_nik}']);
        self::assertSame('Siti Aminah', $tokens['{pemanfaat_penjamin}']);
    }

    public function test_available_documents_filter_by_status(): void
    {
        $service = app(LoanDocumentService::class);

        // draft → hanya proposal (11 dokumen: 7 iter-1/2 + anggota, ktp, catatan_bimbingan + daftar_pemanfaat_v2)
        $draftLoan = $this->seedLoan('draft');
        $draftDocs = $service->availableDocuments($draftLoan);
        self::assertCount(11, $draftDocs);
        foreach ($draftDocs as $doc) {
            self::assertSame('proposal', $doc['stage']);
        }

        // verified → proposal + verification (11 + 7 = 18)
        $verifiedLoan = $this->seedLoan('verified');
        $verifiedDocs = $service->availableDocuments($verifiedLoan);
        self::assertCount(18, $verifiedDocs);
        $verifiedStages = array_unique(array_column($verifiedDocs, 'stage'));
        self::assertContains('proposal', $verifiedStages);
        self::assertContains('verification', $verifiedStages);

        // waiting → + disbursement (11 + 7 + 20 = 38, semua)
        $waitingLoan = $this->seedLoan('waiting');
        $waitingDocs = $service->availableDocuments($waitingLoan);
        self::assertCount(38, $waitingDocs);

        // active → semua 38
        $activeLoan = $this->seedLoan('active');
        $activeDocs = $service->availableDocuments($activeLoan);
        self::assertCount(38, $activeDocs);

        // rescheduled → semua 38 (proposal s.d. aktif tetap bisa dicetak)
        $rescheduledLoan = $this->seedLoan('rescheduled');
        $rescheduledDocs = $service->availableDocuments($rescheduledLoan);
        self::assertCount(38, $rescheduledDocs);
        $rescheduledStages = array_unique(array_column($rescheduledDocs, 'stage'));
        self::assertContains('proposal', $rescheduledStages);
        self::assertContains('verification', $rescheduledStages);
        self::assertContains('disbursement', $rescheduledStages);
    }

    public function test_payload_contains_blade_render_shape(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $payload = $service->payload($loan, 'pengajuan_kredit');

        self::assertArrayHasKey('identity', $payload);
        self::assertArrayHasKey('loan', $payload);
        self::assertArrayHasKey('group', $payload);
        self::assertArrayHasKey('committee', $payload);
        self::assertArrayHasKey('beneficiaries', $payload);
        self::assertArrayHasKey('document', $payload);
        self::assertArrayHasKey('tokens', $payload);
        self::assertArrayHasKey('signature', $payload);

        self::assertSame('pengajuan_kredit', $payload['document']['key']);
        self::assertSame('Surat Pengajuan Kredit', $payload['document']['label']);
        self::assertArrayHasKey('{nama_kelompok}', $payload['tokens']);
        self::assertSame('KLP-001', $payload['group']['code']);
    }

    public function test_disbursement_documents_contain_spk_and_disbursement_date_footer(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        foreach (['spk', 'berita_acara_pencairan', 'rencana_angsuran'] as $documentKey) {
            $payload = $service->payload($loan, $documentKey);
            $meta = $service->resolve($documentKey);
            $rendered = view($meta['view'], $payload)->render();

            self::assertStringContainsString('disbursement-footer', $rendered);
            self::assertStringContainsString('No. SPK: '.$loan->loan_number, $rendered);
            self::assertStringContainsString('Tgl. Cair: '.$payload['tokens']['{tgl_cair}'], $rendered);
        }
    }

    public function test_excluded_documents_do_not_contain_disbursement_footer(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        foreach (['cover_pencairan', 'kuitansi_pencairan', 'kuitansi_anggota', 'kartu_angsuran_anggota'] as $documentKey) {
            $payload = $service->payload($loan, $documentKey);
            $meta = $service->resolve($documentKey);
            $rendered = view($meta['view'], $payload)->render();

            self::assertStringNotContainsString('disbursement-footer', $rendered);
            self::assertStringNotContainsString('No. SPK: '.$loan->loan_number, $rendered);
            self::assertStringNotContainsString('Tgl. Cair: '.$payload['tokens']['{tgl_cair}'], $rendered);
        }
    }

    public function test_signature_template_with_tokens_is_replaced_in_pdf_payload(): void
    {
        // Set template dengan token
        app(SignatureTemplateService::class)->save([
            'proposal' => '<p>Disusun Bagian Kredit &mdash; {produk} &mdash; {nama_kelompok}</p>',
        ]);

        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $payload = $service->payload($loan, 'pengajuan_kredit');

        // Signature harus berisi HTML dengan token ter-replace
        self::assertNotEmpty($payload['signature']);
        self::assertStringContainsString('SPP', $payload['signature']);
        self::assertStringContainsString('Kelompok Tani Maju', $payload['signature']);
        self::assertStringNotContainsString('{produk}', $payload['signature']);
    }

    public function test_render_signature_replaces_report_signature_tokens_for_perjanjian_kredit(): void
    {
        $this->village->update([
            'village_head_name' => 'Pak Kades Sutrisno',
        ]);

        app(SignatureTemplateService::class)->save([
            'perjanjian_kredit' => '<p>Disetujui: {kades} di {desa}, Ketua: {ketua}</p>',
        ]);

        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $result = $service->renderSignature('perjanjian_kredit', $loan);

        self::assertStringNotContainsString('{kades}', $result);
        self::assertStringNotContainsString('{desa}', $result);
        self::assertStringNotContainsString('{ketua}', $result);
        self::assertStringContainsString('Pak Kades Sutrisno', $result);
        self::assertStringContainsString('Desa Makmur', $result);
        self::assertStringContainsString('Budi Santoso', $result);
    }

    public function test_endpoint_returns_pdf_for_known_document(): void
    {
        $loan = $this->seedLoan('active');

        $response = $this->actingAs($this->user)
            ->get("/lending/loans/{$loan->row_id}/documents/pengajuan_kredit");

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_endpoint_returns_422_for_unknown_document(): void
    {
        $loan = $this->seedLoan('active');

        $response = $this->actingAs($this->user)
            ->get("/lending/loans/{$loan->row_id}/documents/xyz_unknown");

        $response->assertStatus(422);
    }

    public function test_endpoint_returns_404_for_missing_loan(): void
    {
        $response = $this->actingAs($this->user)
            ->get('/lending/loans/999999/documents/cover_proposal');

        $response->assertNotFound();
    }

    public function test_spk_restrukturisasi_is_registered_and_renders_legacy_layout(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $meta = $service->resolve('spk_restrukturisasi');
        self::assertSame('Surat Perjanjian Pinjaman Restrukturisasi', $meta['label']);
        self::assertSame('reports.pdf.loan_documents.spk_restrukturisasi', $meta['view']);
        self::assertContains('spk_restrukturisasi', array_column($service->availableDocuments($loan), 'key'));

        $payload = $service->payload($loan, 'spk_restrukturisasi');
        self::assertArrayHasKey('reschedule', $payload);
        self::assertFalse($payload['reschedule']['has_history']);

        $rendered = view($meta['view'], $payload)->render();

        self::assertStringContainsString('SURAT PERJANJIAN PINJAMAN RESTRUKTURISASI', $rendered);
        self::assertStringContainsString('No : '.$loan->loan_number, $rendered);
        self::assertStringContainsString('Yang bertanda tangan dibawah ini, kami :', $rendered);
        self::assertStringContainsString('Pasal 1', $rendered);
        self::assertStringContainsString('Pasal 4', $rendered);
        self::assertStringContainsString('Pihak Pertama;', $rendered);
        self::assertStringContainsString('Materai Rp. 10.000,-', $rendered);
        self::assertStringContainsString('( <u>Budi Santoso</u> ) X', $rendered);
    }

    public function test_spk_restrukturisasi_detects_reschedule_history(): void
    {
        $loan = $this->seedLoan('active');
        LoanStatusHistory::query()->create([
            'loan_row_id' => $loan->row_id,
            'from_status' => 'active',
            'to_status' => 'rescheduled',
            'changed_at' => '2026-03-01 10:00:00',
            'notes' => 'Reschedule. Sisa pokok dialihkan ke pinjaman baru.',
        ]);

        $payload = app(LoanDocumentService::class)->payload($loan, 'spk_restrukturisasi');

        self::assertTrue($payload['reschedule']['has_history']);
        self::assertSame('2026-03-01', $payload['reschedule']['rescheduled_at']);
    }

    public function test_daftar_pemanfaat_variants_render_legacy_columns(): void
    {
        $loan = $this->seedLoan('draft');
        $service = app(LoanDocumentService::class);

        $businessType = BusinessType::query()->create([
            'code' => 'BT-DAGANG',
            'name' => 'Perdagangan',
            'is_active' => true,
        ]);
        MemberBusiness::query()->create([
            'member_row_id' => $this->memberId,
            'business_type_row_id' => $businessType->row_id,
            'name' => 'Warung Budi',
            'is_active' => true,
        ]);

        $metaV2 = $service->resolve('daftar_pemanfaat_v2');
        self::assertSame('Daftar Pemanfaat V2', $metaV2['label']);
        self::assertSame('reports.pdf.loan_documents.daftar_pemanfaat', $metaV2['view']);
        self::assertSame('proposal', $metaV2['stage']);
        self::assertContains('daftar_pemanfaat_v2', array_column($service->availableDocuments($loan), 'key'));
        self::assertSame('reports.pdf.loan_documents.daftar_pemanfaat', $service->resolve('daftar_pemanfaat')['view']);

        $payloadV1 = $service->payload($loan, 'daftar_pemanfaat');
        $payloadV2 = $service->payload($loan, 'daftar_pemanfaat_v2');
        self::assertSame('v1', $payloadV1['variant']);
        self::assertSame('v2', $payloadV2['variant']);
        self::assertSame('Perdagangan', $payloadV2['beneficiaries'][0]['jenis_usaha']);

        $renderedV1 = view($metaV2['view'], $payloadV1)->render();
        self::assertStringContainsString('>Penjamin</th>', $renderedV1);
        self::assertStringContainsString('>JK</th>', $renderedV1);
        self::assertStringNotContainsString('>Jenis Usaha</th>', $renderedV1);
        self::assertStringContainsString('>Siti Aminah<', $renderedV1);

        $renderedV2 = view($metaV2['view'], $payloadV2)->render();
        self::assertStringContainsString('>Jenis Usaha</th>', $renderedV2);
        self::assertStringContainsString('width="20%">Jenis Usaha</th>', $renderedV2);
        self::assertStringNotContainsString('>Penjamin</th>', $renderedV2);
        self::assertStringNotContainsString('>JK</th>', $renderedV2);
        self::assertStringContainsString('Perdagangan', $renderedV2);
    }

    public function test_peserta_asuransi_payload_carries_premium_rate_and_computes_premium(): void
    {
        config(['lending.insurance_premium_rate' => 1.5, 'lending.insurance_mode' => 1]);
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);

        $payload = $service->payload($loan, 'peserta_asuransi');
        self::assertSame(1.5, $payload['premium_rate']);
        self::assertSame(1, $payload['insurance_mode']);

        $rendered = view($service->resolve('peserta_asuransi')['view'], $payload)->render();
        self::assertStringContainsString('Premi (1.5%)', $rendered);
        self::assertStringContainsString('75.000', $rendered);

        config(['lending.insurance_mode' => 2]);
        $payload2 = $service->payload($loan, 'peserta_asuransi');
        $rendered2 = view($service->resolve('peserta_asuransi')['view'], $payload2)->render();
        self::assertStringContainsString('88.500', $rendered2);
    }

    public function test_peserta_asuransi_premium_defaults_to_zero_without_config(): void
    {
        config(['lending.insurance_premium_rate' => 0, 'lending.insurance_mode' => 1]);
        $loan = $this->seedLoan('active');
        $payload = app(LoanDocumentService::class)->payload($loan, 'peserta_asuransi');

        self::assertSame(0.0, $payload['premium_rate']);
    }

    public function test_iptw_allocation_column_label_follows_stage(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $view = $service->resolve('iptw')['view'];

        $disbursement = $service->payload($loan, 'iptw');
        self::assertSame('disbursement', $disbursement['stage']);
        self::assertStringContainsString('>Alokasi</th>', view($view, $disbursement)->render());

        $proposal = $service->payload($loan, 'iptw');
        $proposal['stage'] = 'proposal';
        $proposal['document']['stage'] = 'proposal';
        $rendered = view($view, $proposal)->render();
        self::assertStringContainsString('>Pengajuan</th>', $rendered);
        self::assertStringNotContainsString('>Alokasi</th>', $rendered);
    }

    public function test_pernyataan_tanggung_renteng_prints_all_members_even_when_allocation_zero(): void
    {
        $loan = $this->seedLoan('active');
        $zeroPerson = Person::query()->create([
            'public_id' => (string) Str::ulid(),
            'full_name' => 'Anggota Tanpa Alokasi',
            'national_identity_number' => '3201234567890003',
            'gender' => 'm',
        ]);
        $zeroMember = Member::query()->create([
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $zeroPerson->row_id,
            'organization_unit_row_id' => 1,
            'member_number' => 'AGT-002',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);
        LoanBeneficiary::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $zeroMember->row_id,
            'proposed_amount' => 0,
            'verified_amount' => 0,
            'allocated_amount' => 0,
        ]);

        $service = app(LoanDocumentService::class);
        $payload = $service->payload($loan->fresh(), 'pernyataan_tanggung_renteng');
        $rendered = view($service->resolve('pernyataan_tanggung_renteng')['view'], $payload)->render();

        // Legacy mencetak seluruh pinjaman_anggota tanpa filter alokasi 0.
        self::assertStringContainsString('Budi Santoso', $rendered);
        self::assertStringContainsString('Anggota Tanpa Alokasi', $rendered);
        self::assertStringContainsString('3201234567890003', $rendered);
        self::assertStringContainsString('>2.</td>', $rendered);
    }

    public function test_pernyataan_tanggung_renteng_renders_village_head_nip_when_present(): void
    {
        $this->village->village_head_nip = '197001012000031001';
        $this->village->save();

        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $payload = $service->payload($loan, 'pernyataan_tanggung_renteng');

        self::assertSame('197001012000031001', $payload['group']['district_official_nip']);

        $rendered = view($service->resolve('pernyataan_tanggung_renteng')['view'], $payload)->render();
        self::assertStringContainsString('<small>NIP. 197001012000031001</small>', $rendered);
    }

    public function test_pernyataan_tanggung_renteng_renders_custom_clauses_from_config(): void
    {
        config(['lending.tanggung_renteng_custom_clauses' => ['Klausul kustom pertama.', 'Klausul kustom kedua.']]);
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $payload = $service->payload($loan, 'pernyataan_tanggung_renteng');

        self::assertSame(['Klausul kustom pertama.', 'Klausul kustom kedua.'], $payload['tanggung_renteng_custom_clauses']);

        $rendered = view($service->resolve('pernyataan_tanggung_renteng')['view'], $payload)->render();
        self::assertStringContainsString('<li>Klausul kustom pertama.</li>', $rendered);
        self::assertStringContainsString('<li>Klausul kustom kedua.</li>', $rendered);
        self::assertMatchesRegularExpression('/Klausul kustom kedua\.<\/li>\s*<li>\s*Sanggup menanggung pelunasan/u', $rendered);
    }

    public function test_pernyataan_tanggung_renteng_skips_knowing_block_when_configured(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $view = $service->resolve('pernyataan_tanggung_renteng')['view'];

        $defaultPayload = $service->payload($loan, 'pernyataan_tanggung_renteng');
        self::assertFalse($defaultPayload['skip_knowing_block']);
        self::assertStringContainsString('Mengetahui,', view($view, $defaultPayload)->render());

        config(['lending.skip_knowing_block' => true]);
        $payload = $service->payload($loan, 'pernyataan_tanggung_renteng');
        self::assertTrue($payload['skip_knowing_block']);

        $rendered = view($view, $payload)->render();
        self::assertStringNotContainsString('Mengetahui,', $rendered);
        // Kolom ketua kelompok tetap tercetak.
        self::assertStringContainsString('Ketua Kelompok', $rendered);
        self::assertStringContainsString('Kelompok Tani Maju', $rendered);
    }

    public function test_pengajuan_kredit_uses_other_institution_leader_and_responsible_names(): void
    {
        $institution = OrganizationUnit::query()->create([
            'id' => 10,
            'code' => 'LL-001',
            'name' => 'Koperasi Lembaga Lain',
            'type' => 'other_institution',
            'leader_name' => 'Hadi Pimpinan',
            'responsible_name' => 'Rina Penanggung Jawab',
            'is_active' => true,
        ]);

        $this->group->update(['organization_unit_row_id' => $institution->row_id]);

        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $payload = $service->payload($loan, 'pengajuan_kredit');

        self::assertSame('institution', $payload['borrower_kind']);
        self::assertSame('Hadi Pimpinan', $payload['tokens']['{nama_ketua}']);
        self::assertSame('Rina Penanggung Jawab', $payload['tokens']['{nama_sekretaris}']);

        $rendered = view($service->resolve('pengajuan_kredit')['view'], $payload)->render();

        self::assertStringContainsString('Pimpinan Lembaga', $rendered);
        self::assertStringContainsString('Penanggung Jawab', $rendered);
        self::assertStringContainsString('Hadi Pimpinan', $rendered);
        self::assertStringContainsString('Rina Penanggung Jawab', $rendered);
        self::assertStringNotContainsString('Ketua Kelompok', $rendered);
        self::assertStringNotContainsString('Sekretaris Kelompok', $rendered);
    }

    public function test_pengajuan_kredit_regular_group_keeps_group_officer_tokens(): void
    {
        $loan = $this->seedLoan('active');
        $service = app(LoanDocumentService::class);
        $payload = $service->payload($loan, 'pengajuan_kredit');

        self::assertSame('group', $payload['borrower_kind']);
        self::assertSame('Budi Santoso', $payload['tokens']['{nama_ketua}']);
        self::assertSame('', $payload['tokens']['{nama_sekretaris}']);

        $rendered = view($service->resolve('pengajuan_kredit')['view'], $payload)->render();

        self::assertStringContainsString('Ketua Kelompok', $rendered);
        self::assertStringContainsString('Sekretaris Kelompok', $rendered);
        self::assertStringNotContainsString('Pimpinan Lembaga', $rendered);
    }

    public function test_tagihan_payload_computes_arrears_with_penalty(): void
    {
        config(['lending.billing_penalty_rate' => 0.05]);
        $loan = $this->seedLoan('active');

        // Dua angsuran jatuh tempo (pokok 1.000.000 + jasa 100.000), satu belum jatuh tempo.
        foreach ([[1, '2026-01-25', 500000, 50000], [2, '2026-02-25', 500000, 50000], [3, '2099-03-25', 500000, 50000]] as [$n, $due, $p, $i]) {
            LoanInstallment::query()->create([
                'loan_row_id' => $loan->row_id,
                'installment_number' => $n,
                'due_date' => $due,
                'principal_due' => $p,
                'principal_paid' => 0,
                'interest_due' => $i,
                'interest_paid' => 0,
                'penalty_due' => 0,
                'penalty_paid' => 0,
                'status' => 'pending',
            ]);
        }

        // Pembayaran parsial: pokok 200.000 + jasa 30.000.
        $payment = LoanPayment::query()->create([
            'loan_row_id' => $loan->row_id,
            'payment_number' => 'PAY-DOC-1',
            'paid_at' => '2026-02-01 00:00:00',
            'amount' => 230000,
        ]);
        foreach ([['principal', 200000], ['interest', 30000]] as [$component, $amount]) {
            LoanPaymentAllocation::query()->create([
                'payment_row_id' => $payment->row_id,
                'installment_row_id' => null,
                'component' => $component,
                'amount' => $amount,
            ]);
        }

        $payload = app(LoanDocumentService::class)->payload($loan, 'tagihan');
        $arrears = $payload['arrears'];

        // Tunggakan pokok = 1.000.000 - 200.000; jasa = 100.000 - 30.000.
        self::assertSame(800000.0, $arrears['principal']);
        self::assertSame(70000.0, $arrears['interest']);
        self::assertSame(0.05, $arrears['penalty_rate']);
        self::assertSame(43500.0, $arrears['penalty']); // 5% x 870.000
        self::assertSame(913500.0, $arrears['total']);

        // Blade: denda = nomor 3, total tanpa nomor, nilai tercetak.
        $rendered = view($payload['document']['view'], $payload)->render();
        self::assertStringContainsString('Rp. 800.000', $rendered);
        self::assertStringContainsString('Rp. 70.000', $rendered);
        self::assertStringContainsString('Rp. 43.500', $rendered);
        self::assertStringContainsString('Rp. 913.500', $rendered);
        self::assertStringContainsString('Denda 5% dari Tunggakan', $rendered);
        self::assertStringContainsString('<b>Total Tunggakan</b>', $rendered);
    }

    public function test_tagihan_arrears_zero_without_due_installments(): void
    {
        $loan = $this->seedLoan('active');

        $payload = app(LoanDocumentService::class)->payload($loan, 'tagihan');
        $arrears = $payload['arrears'];

        self::assertSame(0.0, $arrears['principal']);
        self::assertSame(0.0, $arrears['interest']);
        self::assertSame(0.0, $arrears['penalty']);
        self::assertSame(0.0, $arrears['total']);
    }

    private function seedLoan(string $status): Loan
    {
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => $this->loanId++,
            'loan_number' => 'PK-DOC-'.str_pad((string) ($this->loanId * 1000), 6, '0', STR_PAD_LEFT),
            'proposed_at' => '2026-02-01',
            'verified_at' => $status === 'draft' ? null : '2026-02-10',
            'approved_at' => in_array($status, ['waiting', 'approved', 'active', 'disbursed', 'completed']) ? '2026-02-15' : null,
            'funded_at' => in_array($status, ['waiting', 'approved', 'active', 'disbursed', 'completed']) ? '2026-02-20' : null,
            'disbursed_at' => in_array($status, ['active', 'disbursed', 'completed']) ? '2026-02-25' : null,
            'principal_amount' => 5000000,
            'interest_rate' => 1.5,
            'service_rate_total' => 18.0,
            'term_months' => 12,
            'installment_method' => 'flat',
            'principal_frequency' => 'monthly',
            'interest_frequency' => 'monthly',
            'verification_notes' => 'Kelompok aktif dan memiliki simpanan rutin.',
            'status' => $status,
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanBeneficiary::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $this->memberId,
            'proposed_amount' => 5000000,
            'verified_amount' => 5000000,
            'allocated_amount' => 5000000,
        ]);

        if (in_array($status, ['waiting', 'approved', 'active', 'disbursed', 'completed'], true)) {
            LoanCommittee::query()->create([
                'loan_row_id' => $loan->row_id,
                'position' => 'chair',
                'member_row_id' => $this->memberId,
                'member_name_snapshot' => 'Budi Santoso',
                'snapshot_at' => '2026-02-20',
            ]);
        }

        return $loan;
    }
}
