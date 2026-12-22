<?php

namespace App\Support\Users;

use App\Models\AdminActivity;
use App\Models\AdPhoto;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\User;
use App\Support\Ads\AdCounters;
use App\Support\Cache\PageCache;
use App\Support\Files\PrivateFiles;
use App\Support\Search\SearchTerms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admin "Delete account" (PR 116): removes a customer and everything that is theirs, for good:
 * ads (with photo files), chats, saved ads and searches, follows, ratings, reports they sent,
 * shop (with logo), ID photos, API keys, sign-in sessions, reset links and contact messages.
 * Payments stay in the money books without the link to the person (and without the receipt photo).
 * The activity log keeps "account #id deleted", never the name or email.
 */
class AccountEraser
{
    /** @return array{ads: int, files: int} */
    public static function erase(User $user): array
    {
        // Collect the files first; delete them after the database (then nothing points to them any more).
        $files = [];
        foreach (AdPhoto::where('user_id', $user->id)->get(['id', 'disk', 'variants', 'upload_path']) as $photo) {
            if ($photo->upload_path) {
                $files['local'][$photo->upload_path] = true;
            }
            foreach ($photo->variants ?? [] as $formats) {
                foreach ($formats as $path) {
                    $files[$photo->disk][$path] = true;
                }
            }
        }
        $receipts = Payment::where('user_id', $user->id)->whereNotNull('receipt_path')->pluck('receipt_path')->all();
        $ads = $user->ads()->withTrashed()->count();
        $id = $user->id;

        DB::transaction(function () use ($user, $id) {
            Payment::where('user_id', $id)->update(['user_id' => null, 'receipt_path' => null]);
            DB::table('sessions')->where('user_id', $id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('contact_messages')->where('email', $user->email)->delete();
            // Old log lines about them lose the name and details (staff can still see that something happened).
            AdminActivity::where('subject_type', 'user')->where('subject_id', $id)
                ->update(['summary' => "Account #{$id} (deleted)", 'details' => null]);
            Shop::where('user_id', $id)->get()->each(fn (Shop $shop) => $shop->delete()); // deletes the logo
            $user->delete(); // ID photos (model event) + everything else by the database (cascade)
        });

        foreach ($receipts as $receipt) {
            rescue(fn () => PrivateFiles::delete($receipt), report: false);
        }
        $count = 0;
        foreach ($files as $disk => $paths) {
            foreach (array_chunk(array_keys($paths), 500) as $chunk) {
                rescue(fn () => Storage::disk($disk)->delete($chunk), report: false);
                $count += count($chunk);
            }
        }

        PageCache::bump();
        AdCounters::refreshAll();
        SearchTerms::rebuild(); // no suggestions for words of their ads

        return ['ads' => $ads, 'files' => $count];
    }
}
