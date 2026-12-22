<?php

namespace App\Http\Controllers\Ads;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAdPhoto;
use App\Models\AdPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Photos are uploaded one by one while the seller fills in the form
 * (so a slow connection doesn't lose everything at "Submit").
 */
class AdPhotoController extends Controller
{
    /** Max photos waiting to be attached to an ad, per user and day (stops abuse). */
    private const MAX_UNATTACHED = 24;

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            // Real image check (not just the file name): mimes uses the file content.
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:12288', 'dimensions:min_width=200,min_height=200,max_width=12000,max_height=12000'],
        ]);

        $user = $this->authUser($request);
        // Only photos of the last day count: photos of a form that was never sent must not block the seller for ever
        // (bug hunt 2026-12-22). A spammer still gets at most 24 a day.
        $waiting = AdPhoto::where('user_id', $user->id)->whereNull('ad_id')->where('created_at', '>=', now()->subDay())->count();
        abort_if($waiting >= self::MAX_UNATTACHED, 429, __('ads.photos.too_many'));

        $file = $request->file('photo');
        $path = $file->storeAs('uploads/'.$user->id, Str::uuid().'.'.$file->extension(), 'local');

        $photo = AdPhoto::create([
            'user_id' => $user->id,
            'upload_path' => $path,
            'status' => 'processing',
        ]);

        ProcessAdPhoto::dispatch($photo->id);

        return response()->json(['id' => $photo->id, 'status' => $photo->refresh()->status], 201);
    }

    public function destroy(Request $request, AdPhoto $photo): JsonResponse
    {
        // Only your own photo, and only while it's not part of an ad yet.
        abort_unless($photo->user_id === $this->authUser($request)->id && $photo->ad_id === null, 404);

        if ($photo->upload_path) {
            Storage::disk('local')->delete($photo->upload_path);
        }
        foreach ($photo->variants ?? [] as $formats) {
            Storage::disk($photo->disk)->delete(array_values($formats));
        }
        $photo->delete();

        return response()->json(['deleted' => true]);
    }
}
