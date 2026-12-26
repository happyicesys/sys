<?php

namespace Tests\Feature;

use App\Jobs\Ota\ServeOtaChunkOverMqtt;
use App\Jobs\Ota\ServeOtaManifestOverMqtt;
use App\Models\ApkRelease;
use App\Models\User;
use App\Models\Vend;
use App\Services\OtaChannelResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * VMC firmware as its own OTA channel (2026-12-23). What must never happen: a machine gets an APK where it asked
 * for firmware or the reverse, or a firmware poll overwrites the APK version ConnectVend keeps for a machine.
 */
class VmcFirmwareOtaTest extends TestCase
{
    use RefreshDatabase;

    private const PKG = 'vmc.stm32f103';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
    }

    private function firmware(int $version = 0x396, int $size = 114752): string
    {
        $b = str_repeat("\x5a", $size);
        $b = substr_replace($b, pack('VV', 0x20009AC8, 0x08010221), 0, 8);
        $b = substr_replace($b, pack('V', $version), 0x200, 4);

        return $b.str_repeat("\x11", 256).pack('v', 256).'HIVMCSG1';
    }

    private function vend(int $code, string $board = 'ZC-328', int $ver = 0x395): Vend
    {
        $vend = new Vend;
        $vend->forceFill([
            'code' => $code, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_active' => true, 'operator_id' => 1,
            'private_key' => 'k', 'apk_version_code' => 336, 'apk_ver_json' => ['deviceType' => $board], 'parameter_json' => ['Ver' => $ver],
        ])->save();

        return $vend->refresh();
    }

    private function release(string $channel, int $version, string $package): ApkRelease
    {
        return ApkRelease::create([
            'channel' => $channel, 'package_name' => $package, 'version_code' => $version, 'version_name' => dechex($version),
            'file_url' => "https://example.test/{$channel}-{$version}", 'file_path' => "x/{$channel}-{$version}", 'sha256' => str_repeat('a', 64),
            'size_bytes' => 115018, 'rollout_permille' => 1000, 'min_supported_version_code' => 0x395, 'status' => ApkRelease::STATUS_PUBLISHED,
        ]);
    }

    private function poll(int $vend, int $version, string $package = self::PKG)
    {
        return $this->get("/ota/manifest?vend_code={$vend}&versionCode={$version}&package={$package}");
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        foreach (['read', 'create', 'update', 'delete'] as $verb) {
            Permission::findOrCreate("{$verb} apk-releases", 'web');
            $user->givePermissionTo("{$verb} apk-releases");
        }

        return $user;
    }

    private function upload(string $bytes, array $extra = [])
    {
        return $this->actingAs($this->staff())->from('/apk-releases')->post('/apk-releases/releases', $extra + [
            'channel' => 'vmc', 'apk' => UploadedFile::fake()->createWithContent('vmc.bin', $bytes), 'rollout_permille' => 0,
        ]);
    }

    public function test_a_firmware_poll_gets_firmware_and_leaves_the_apk_check_in_alone(): void
    {
        $vend = $this->vend(2031);
        $this->release('vmc', 0x396, self::PKG);
        $this->release('vending', 400, 'com.venderroute');

        $this->poll(2031, 0x395)->assertOk()->assertJson(['versionCode' => 0x396, 'minSupportedVersionCode' => 0x395]);
        $this->assertSame(336, $vend->refresh()->apk_version_code);
        $this->assertNull($vend->apk_checked_in_at);
        $this->poll(2031, 0x396)->assertNoContent();

        $this->poll(2031, 336, 'com.venderroute')->assertOk()->assertJson(['versionCode' => 400]);
        $this->assertNotNull($vend->refresh()->apk_checked_in_at);
    }

    public function test_apks_and_firmware_never_cross(): void
    {
        $this->vend(83, 'ZC-83A');
        $this->vend(2031);
        $this->release('vending_small', 5000, 'com.venderroute.small');
        $this->release('vending', 5000, 'com.venderroute');
        // no firmware published: a firmware poll gets nothing, never an APK, on either board
        $this->poll(83, 0x395)->assertNoContent();
        $this->poll(2031, 0x395)->assertNoContent();

        ApkRelease::query()->delete();
        $this->release('vmc', 0x396, self::PKG);
        $this->poll(2031, 335, 'com.venderroute')->assertNoContent();
        $this->poll(83, 15, 'com.venderroute.small')->assertNoContent();
        $this->get('/ota/manifest?vend_code=2031&versionCode=1')->assertNoContent();
        $this->get('/ota/manifest?versionCode=1')->assertNoContent();

        $r = app(OtaChannelResolver::class);
        config(['ota.channels' => array_reverse(config('ota.channels'), true)]); // whatever the order
        $this->assertSame('vending', $r->catchAllChannel());
        $this->assertSame('vending', $r->resolve(null, Vend::where('code', 2031)->first()));
    }

    public function test_the_version_is_read_from_the_file(): void
    {
        $this->upload($this->firmware(), ['version_code' => 9999, 'version_name' => '918'])->assertSessionHasNoErrors();
        $row = ApkRelease::sole();
        $this->assertSame(['vmc', 0x396, 0x395, 'draft', self::PKG], [$row->channel, $row->version_code, $row->min_supported_version_code, $row->status, $row->package_name]);
        $this->assertSame(hash('sha256', $this->firmware()), $row->sha256);
        $this->assertStringEndsWith('.bin', $row->file_path);

        $this->upload($this->firmware())->assertSessionHasErrors('version_code'); // once per version
        $this->upload($this->firmware(0x397))->assertSessionHasNoErrors();
        $this->assertSame('919', ApkRelease::where('version_code', 0x397)->value('version_name'));
        $this->upload($this->firmware(0x1004))->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1004') && ! str_contains($m, '4100'));
        $this->assertSame('1004', ApkRelease::where('version_code', 0x1004)->value('version_name'));
    }

    public function test_wrong_files_are_refused(): void
    {
        $unsigned = substr($this->firmware(), 0, 114752);
        $apk = substr_replace($this->firmware(), "PK\x03\x04", 0, 4);
        foreach (['small', $unsigned, $apk, $this->firmware(0x394), $this->firmware(0x396, 120000), ''] as $bytes) {
            $this->upload($bytes)->assertSessionHasErrors('apk');
        }
        $this->assertSame(0, ApkRelease::count());
        // and firmware does not get into an APK tab
        $this->upload($this->firmware(), ['channel' => 'vending', 'version_code' => 401, 'version_name' => 'x'])->assertSessionHasErrors('apk');
    }

    public function test_the_tab_counts_vmc_versions_and_the_push_reaches_only_machines_that_can_take_it(): void
    {
        $this->vend(1, 'ZC-328', 0x392);
        $this->vend(2, 'ZC-83A', 0x392);
        $this->vend(3, 'ZC-328', 0x395);
        $this->vend(4)->forceFill(['parameter_json' => null])->save();
        $this->vend(5, 'ZC-328', 0x1003);
        $this->vend(6, 'ZC-328', 0x711)->forceFill(['is_active' => false])->save(); // retired: only in the inactive total
        $this->vend(7, 'ZC-328', 0x392)->forceFill(['is_active' => false])->save();
        $user = $this->staff();

        $this->actingAs($user)->get('/apk-releases?channel=vmc')->assertInertia(fn ($p) => $p
            ->where('fleetCount', 4)
            ->where('fleetInactiveCount', 2)
            ->where('fleetVersions', [
                ['version_code' => 0x1003, 'label' => '1003', 'total' => 1],
                ['version_code' => 0x395, 'label' => '395 (917)', 'total' => 1],
                ['version_code' => 0x392, 'label' => '392 (914)', 'total' => 2],
            ]));
        $this->actingAs($user)->getJson('/apk-releases/fleet-machines?channel=vmc&version_code='.(0x392))->assertOk()->assertJsonPath('total', 2);

        Queue::fake();
        $this->actingAs($user)->post('/apk-releases/push-ota-check', ['channel' => 'vmc'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, ' 2 machine'));
    }

    public function test_a_board_without_https_gets_the_same_over_mqtt(): void
    {
        $vend = $this->vend(2031);
        $bytes = $this->firmware();
        Storage::put('x/vmc-918', $bytes);
        $this->release('vmc', 0x396, self::PKG)->update(['sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes)]);
        $sent = [];
        $this->mock(\App\Services\MqttService::class, function ($m) use (&$sent) {
            $m->shouldReceive('publishVend')->andReturnUsing(function ($v, $fid, $data) use (&$sent) {
                $sent[] = $data;
            });
        });

        ServeOtaManifestOverMqtt::dispatchSync($vend->id, ['rid' => 1, 'ver' => 0x395, 'pkg' => self::PKG]);
        ServeOtaChunkOverMqtt::dispatchSync($vend->id, ['rid' => 2, 'ver' => 0x396, 'sha' => hash('sha256', $bytes), 'off' => 100000, 'len' => 65536, 'pkg' => self::PKG]);

        $this->assertSame(0x396, $sent[0]['manifest']['versionCode']);
        $this->assertSame(substr($bytes, 100000), base64_decode($sent[1]['data']));
        $this->assertNull($vend->refresh()->apk_checked_in_at);
    }
}
