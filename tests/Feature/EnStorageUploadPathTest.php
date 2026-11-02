<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Http\Controllers\MasterData\MemberController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Support\UploadsDisk;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class EnStorageUploadPathTest extends TestCase
{
    private string $tempTestingDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempTestingDir = sys_get_temp_dir().'/sidbm_upload_test_'.uniqid();
        if (! is_dir($this->tempTestingDir)) {
            mkdir($this->tempTestingDir, 0777, true);
        }

        $driver = Storage::createLocalDriver(['driver' => 'local', 'root' => $this->tempTestingDir]);
        Storage::set('enstorage', $driver);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempTestingDir)) {
            @rmdir($this->tempTestingDir);
        }

        parent::tearDown();
    }

    public function test_uploads_disk_name_and_disk_follows_config(): void
    {
        config(['filesystems.uploads_disk' => 'enstorage']);

        $this->assertSame('enstorage', UploadsDisk::name());
        $this->assertNotSame('public', UploadsDisk::name());

        UploadsDisk::disk()->put('member-ktp.jpg', 'ktp-binary-data');
        $this->assertTrue(Storage::disk('enstorage')->exists('member-ktp.jpg'));

        UploadsDisk::disk()->delete('member-ktp.jpg');
        $this->assertFalse(Storage::disk('enstorage')->exists('member-ktp.jpg'));
    }

    public function test_uploads_disk_url_and_null_safety(): void
    {
        config(['filesystems.uploads_disk' => 'enstorage']);

        $url = UploadsDisk::url('identity-photos/1/ktp.jpg');
        $this->assertNotNull($url);
        $this->assertIsString($url);
        $this->assertStringContainsString('ktp.jpg', $url);

        $this->assertNull(UploadsDisk::url(null));
        $this->assertNull(UploadsDisk::url(''));
        $this->assertNull(UploadsDisk::url('   '));
    }

    public function test_member_controller_builds_identity_photo_url(): void
    {
        config(['filesystems.uploads_disk' => 'enstorage']);

        $person = new Person([
            'identity_photo_path' => 'identity-photos/1/ktp.jpg',
        ]);
        $person->updated_at = Carbon::now();
        $expectedTimestamp = $person->updated_at->timestamp;

        $member = new Member([
            'row_id' => 1,
            'id' => 1,
            'member_number' => 'MBR-001',
            'public_id' => '01HXYZ00000000000000000001',
            'status' => 'active',
        ]);
        $member->setRelation('person', $person);
        $member->setRelation('village', null);
        $member->setRelation('address', null);
        $member->setRelation('business', null);
        $member->setRelation('guarantor', null);
        $member->setRelation('groupMemberships', collect());

        $controller = new MemberController;
        $memberData = $controller->formMember($member);

        $this->assertSame('identity-photos/1/ktp.jpg', $memberData['identity_photo_path']);
        $this->assertArrayHasKey('identity_photo_url', $memberData);
        $this->assertNotNull($memberData['identity_photo_url']);

        $this->assertStringContainsString('ktp.jpg', $memberData['identity_photo_url']);
        $this->assertStringContainsString('v='.$expectedTimestamp, $memberData['identity_photo_url']);

        // When person has no identity photo
        $emptyPerson = new Person(['identity_photo_path' => null]);
        $emptyMember = new Member(['row_id' => 2]);
        $emptyMember->setRelation('person', $emptyPerson);
        $emptyMember->setRelation('village', null);
        $emptyMember->setRelation('address', null);
        $emptyMember->setRelation('business', null);
        $emptyMember->setRelation('guarantor', null);

        $emptyData = $controller->formMember($emptyMember);
        $this->assertNull($emptyData['identity_photo_url']);
    }

    public function test_handle_inertia_requests_shared_user_photo_url(): void
    {
        config(['filesystems.uploads_disk' => 'enstorage']);

        $user = new User([
            'photo_path' => 'users/42/photo.jpg',
        ]);
        $user->updated_at = now();

        $request = Request::create('/', 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $user);

        $middleware = new HandleInertiaRequests;
        $shared = $middleware->share($request);

        $this->assertArrayHasKey('auth', $shared);
        $photoUrl = $shared['auth']['user']['photo_url'] ?? null;
        $this->assertNotNull($photoUrl);
        $this->assertStringContainsString('photo.jpg', $photoUrl);
        $this->assertStringContainsString('v=', $photoUrl);
    }

    public function test_members_show_vue_file_consistency(): void
    {
        $vuePath = resource_path('js/Pages/MasterData/Members/Show.vue');
        $this->assertFileExists($vuePath);

        $content = (string) file_get_contents($vuePath);

        // Ensure hardcoded storage path is removed
        $this->assertStringNotContainsString('/storage/${props.member.identity_photo_path}', $content);
        $this->assertStringNotContainsString("asset('storage/", $content);
        $this->assertStringNotContainsString("Storage::disk('public')", $content);

        // Ensure it relies on identity_photo_url
        $this->assertStringContainsString('identity_photo_url', $content);
    }
}
