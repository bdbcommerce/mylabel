<?php

namespace App\Services\Website;

use App\Models\Banner;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The home hero slider (S6, user 2026-11-04).
 *
 * - At most MAX_ON slides may be on and not ended (live + scheduled). Saving one more turned on is refused
 *   (SliderFull); saving turned off always works. Checked in a transaction with every banner row locked, so two
 *   admins can't both take the last place.
 * - Order: only the slides on the slider have one (position). A slide that joins the slider goes to the end; move()
 *   swaps neighbours and renumbers 1..n. Ended slides drop out at read time (no cron).
 * - Images on the public disk under website/banners/{id}/; replacing or removing deletes the old file, delete() is a
 *   hard delete that removes the folder.
 * - liveFor() is what the shop's home slider shows in a language (pass 2).
 */
class BannerSlider
{
    public const MAX_ON = 5;

    public const MAX_KILOBYTES = 5120;

    /** @var list<string> */
    public const MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    /** Below these sizes a warning is shown (never an error). */
    public const DESKTOP_MIN = [1440, 480];

    public const PHONE_MIN = [900, 675];

    /**
     * Slides on the slider (live and scheduled), in slider order.
     *
     * @return Collection<int, Banner>
     */
    public function onSlider(): Collection
    {
        return Banner::query()->onSlider()->inSliderOrder()->get();
    }

    /**
     * Slides that are off or ended, newest first.
     *
     * @return Collection<int, Banner>
     */
    public function offOrEnded(): Collection
    {
        $onIds = Banner::query()->onSlider()->select('id');

        return Banner::query()->whereNotIn('id', $onIds)->latest('updated_at')->latest('id')->get();
    }

    public function placesUsed(): int
    {
        return Banner::query()->onSlider()->count();
    }

    /**
     * What the shop's home slider shows today to visitors of $locale: live slides with a title in that language, in
     * slider order. Empty → the shop keeps its standard hero.
     *
     * @return Collection<int, Banner>
     */
    public function liveFor(string $locale): Collection
    {
        return Banner::query()->live()->inSliderOrder()->get()
            ->filter(fn (Banner $banner): bool => $banner->isShownIn($locale))
            ->values();
    }

    /**
     * Create or update a slide. $attributes: title/text/button_text (per-locale arrays), link, is_enabled, starts_on,
     * ends_on (Y-m-d or null).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws SliderFull
     */
    public function save(Banner $banner, array $attributes, User $actor, ?UploadedFile $desktop = null, ?UploadedFile $phone = null, bool $removePhone = false): Banner
    {
        $oldFiles = [];

        DB::transaction(function () use ($banner, $attributes, $actor, $desktop, $phone, $removePhone, &$oldFiles): void {
            Banner::query()->lockForUpdate()->get(['id']);

            $wasOnSlider = $banner->exists && Banner::query()->onSlider()->whereKey($banner->id)->exists();

            $banner->fill($attributes);
            $banner->updated_by = $actor->id;
            $banner->created_by ??= $actor->id;
            $banner->desktop_image ??= '';

            $joinsSlider = $banner->state()->usesSliderPlace();

            if ($joinsSlider) {
                $others = Banner::query()->onSlider()->when($banner->exists, fn ($query) => $query->whereKeyNot($banner->id))->inSliderOrder()->get();

                if ($others->count() >= self::MAX_ON) {
                    throw new SliderFull($others);
                }

                if (! $wasOnSlider) {
                    $banner->position = (int) $others->max('position') + 1;
                }
            }

            $banner->save();

            if ($desktop !== null) {
                $oldFiles[] = $banner->getOriginal('desktop_image');
                $banner->desktop_image = $desktop->store(Banner::directory($banner->id), Banner::DISK);
            }

            if ($phone !== null) {
                $oldFiles[] = $banner->getOriginal('phone_image');
                $banner->phone_image = $phone->store(Banner::directory($banner->id), Banner::DISK);
            } elseif ($removePhone && $banner->phone_image !== null) {
                $oldFiles[] = $banner->phone_image;
                $banner->phone_image = null;
            }

            $banner->save();
        });

        $oldFiles = array_filter($oldFiles, fn (?string $path): bool => filled($path) && ! in_array($path, [$banner->desktop_image, $banner->phone_image], true));

        if ($oldFiles !== []) {
            Storage::disk(Banner::DISK)->delete(array_values($oldFiles));
        }

        return $banner;
    }

    /**
     * Move a slide on the slider one place earlier (-1) or later (+1). False when it can't move.
     */
    public function move(Banner $banner, int $direction): bool
    {
        return DB::transaction(function () use ($banner, $direction): bool {
            Banner::query()->lockForUpdate()->get(['id']);

            $ids = Banner::query()->onSlider()->inSliderOrder()->pluck('id')->all();
            $index = array_search($banner->id, $ids, true);
            $target = $index === false ? false : $index + ($direction < 0 ? -1 : 1);

            if ($index === false || ! isset($ids[$target])) {
                return false;
            }

            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

            foreach ($ids as $place => $id) {
                Banner::query()->whereKey($id)->update(['position' => $place + 1]);
            }

            return true;
        });
    }

    /**
     * Delete a slide for good, with its images.
     */
    public function delete(Banner $banner): void
    {
        $banner->delete();

        Storage::disk(Banner::DISK)->deleteDirectory(Banner::directory($banner->id));
    }

    /**
     * The width and height of an image file, or null when it can't be read.
     *
     * @return array{int, int}|null
     */
    public static function dimensions(UploadedFile $file): ?array
    {
        $size = @getimagesize($file->getRealPath());

        return $size === false ? null : [(int) $size[0], (int) $size[1]];
    }

    /**
     * True when the image is smaller than the recommended minimum (warning only).
     *
     * @param  array{int, int}  $minimum
     */
    public static function isBelow(UploadedFile $file, array $minimum): bool
    {
        $size = self::dimensions($file);

        return $size !== null && ($size[0] < $minimum[0] || $size[1] < $minimum[1]);
    }

    /**
     * A Y-m-d date from the form, or null.
     */
    public static function day(?string $value): ?string
    {
        return filled($value) ? Carbon::parse($value)->toDateString() : null;
    }
}
