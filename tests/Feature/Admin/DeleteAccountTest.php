<?php

namespace Tests\Feature\Admin;

use App\Models\Ad;
use App\Models\AdminActivity;
use App\Models\AdPhoto;
use App\Models\Payment;
use App\Models\User;
use App\Models\VerificationRequest;
use App\Support\Admin\Activity;
use App\Support\Features\FeatureManager;
use App\Support\Files\PrivateFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admin "Delete account" (PR 116). The Privacy page promises: "contact us and we will remove your account".
 */
class DeleteAccountTest extends AdminTestCase
{
    private User $customer;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->customer = User::factory()->completed()->create(['name' => 'Hodan Delete', 'email' => 'hodan@example.com']);
        $this->other = User::factory()->completed()->create();
    }

    /** Everything that is theirs, with real files. */
    private function fill(): array
    {
        $ad = Ad::factory()->live()->create(['user_id' => $this->customer->id, 'title' => 'Hodan bike for sale']);
        $photo = AdPhoto::factory()->create(['ad_id' => $ad->id, 'user_id' => $this->customer->id, 'upload_path' => 'uploads/hodan-original.jpg']);
        foreach ($photo->variants as $formats) {
            foreach ($formats as $path) {
                Storage::disk('public')->put($path, 'x');
            }
        }
        Storage::disk('local')->put('uploads/hodan-original.jpg', 'x');
        $otherAd = Ad::factory()->live()->create(['user_id' => $this->other->id]);

        $this->customer->favourites()->attach($otherAd->id);
        DB::table('saved_searches')->insert(['user_id' => $this->customer->id, 'label' => 'Bikes', 'criteria' => '[]', 'hash' => 'h1', 'checked_until' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sessions')->insert(['id' => 'hodan-session', 'user_id' => $this->customer->id, 'payload' => 'x', 'last_activity' => time()]);
        DB::table('password_reset_tokens')->insert(['email' => 'hodan@example.com', 'token' => 'x', 'created_at' => now()]);
        DB::table('contact_messages')->insert(['name' => 'Hodan', 'email' => 'hodan@example.com', 'topic' => 'other', 'message' => 'Please delete me', 'locale' => 'en', 'created_at' => now()]);

        $id = VerificationRequest::forceCreate(['user_id' => $this->customer->id, 'id_type' => 'passport', 'file_path' => PrivateFiles::put(VerificationRequest::FOLDER, 'id-photo-bytes'), 'status' => 'pending']);
        $receipt = PrivateFiles::put('receipts', 'receipt-bytes');
        $payment = new Payment(['ad_id' => $ad->id, 'purpose' => 'boost', 'package' => 'top', 'method' => 'evc_plus', 'amount_cents' => 300, 'currency' => 'USD', 'reference' => 'HODAN1', 'is_test' => false]);
        $payment->forceFill(['user_id' => $this->customer->id, 'status' => 'pending', 'receipt_path' => $receipt])->save();

        Activity::log('user.banned', 'Banned Hodan Delete (#'.$this->customer->id.'): spam', $this->customer, ['reason' => 'spam']);

        return compact('ad', 'photo', 'otherAd', 'id', 'receipt', 'payment');
    }

    public function test_super_admin_deletes_everything_of_the_customer(): void
    {
        $made = $this->fill();
        $staff = $this->asStaff();
        $version = Cache::get('page-cache:version');

        $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => 'HODAN@example.com '])
            ->assertOk()->assertJson(['deleted' => true, 'ads' => 1]);

        $id = $this->customer->id;
        $this->assertNull(User::find($id));
        $this->assertNull(Ad::withTrashed()->find($made['ad']->id));
        $this->assertSame(0, AdPhoto::where('user_id', $id)->count());
        foreach (['favourites', 'saved_searches', 'sessions', 'verification_requests'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $id)->count(), $table);
        }
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'hodan@example.com')->count());
        $this->assertSame(0, DB::table('contact_messages')->where('email', 'hodan@example.com')->count());

        // Files are gone: photos, the original upload, the ID photo and the receipt.
        foreach ($made['photo']->variants as $formats) {
            foreach ($formats as $path) {
                Storage::disk('public')->assertMissing($path);
            }
        }
        Storage::disk('local')->assertMissing('uploads/hodan-original.jpg');
        $this->assertSame([], Storage::disk('local')->allFiles(VerificationRequest::FOLDER));
        Storage::disk('local')->assertMissing($made['receipt']);

        // The payment stays in the books, without the person or the receipt.
        $payment = Payment::find($made['payment']->id);
        $this->assertNotNull($payment);
        $this->assertNull($payment->user_id);
        $this->assertNull($payment->receipt_path);
        $this->assertSame(300, (int) $payment->amount_cents);

        // The activity log keeps what happened, never the name or the reason.
        $this->assertSame(0, AdminActivity::where('summary', 'like', '%Hodan%')->count());
        $this->assertSame(0, AdminActivity::where('details', 'like', '%spam%')->count());
        $log = AdminActivity::where('action', 'user.deleted')->sole();
        $this->assertSame($staff->id, $log->user_id);
        $this->assertSame("Deleted account #{$id} (1 ads)", $log->summary);

        // Other people's things stay; saved pages refresh.
        $this->assertNotNull(Ad::find($made['otherAd']->id));
        $this->assertNotNull(User::find($this->other->id));
        $this->assertNotSame($version, Cache::get('page-cache:version'));
        $this->get('/seller/'.$id)->assertNotFound();
    }

    /** Payments of a deleted customer still show in Admin → Payments (no crash), as "Deleted account". */
    public function test_payments_list_still_works_after_a_delete(): void
    {
        app(FeatureManager::class)->set('boosts', true);
        $made = $this->fill();
        $this->asStaff();
        $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => 'hodan@example.com'])->assertOk();

        $rows = $this->getJson('/admin/api/payments')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $made['payment']->id);
        $this->assertNotNull($row);
        $this->assertNull($row['user']);
    }

    public function test_wrong_confirmation_deletes_nothing(): void
    {
        $this->asStaff();
        $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => 'someone@example.com'])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->deleteJson('/admin/api/users/'.$this->customer->id, [])->assertStatus(422);
        $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => ['hodan@example.com']])->assertStatus(422);
        $this->assertNotNull(User::find($this->customer->id));
    }

    public function test_only_super_admin_and_never_staff_accounts(): void
    {
        foreach (['moderator', 'support'] as $role) {
            $this->flushSession();
            $this->asStaff($role);
            $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => 'hodan@example.com'])->assertForbidden();
        }
        $this->flushSession();
        $this->asStaff();
        $moderator = $this->staff('moderator');
        $this->deleteJson('/admin/api/users/'.$moderator->id, ['confirm' => $moderator->email])->assertStatus(422);
        $this->assertNotNull(User::find($moderator->id));
        $this->assertNotNull(User::find($this->customer->id));
    }

    public function test_switch_off_removes_the_tool(): void
    {
        app(FeatureManager::class)->set('admin.delete_account', false);
        $this->asStaff();
        $this->getJson('/admin/api/me')->assertJsonPath('user.delete_account', false);
        $this->deleteJson('/admin/api/users/'.$this->customer->id, ['confirm' => 'hodan@example.com'])->assertNotFound();
        $this->assertNotNull(User::find($this->customer->id));
    }
}
