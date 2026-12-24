<?php

declare(strict_types=1);

use App\Models\BlogPost;
use App\Settings\ContentSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Turns the blog on with further settings of the «Блог» tab. */
function enableBlog(array $values = []): void
{
    $settings = app(ContentSettings::class);

    foreach (['blog_enabled' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
}

function article(array $attributes = []): BlogPost
{
    return BlogPost::factory()->published()->create($attributes);
}

/** A temporary upload of the article form, as FileUpload leaves it. */
function coverUpload(int $width = 2000, int $height = 1000, string $name = 'cover.jpg'): string
{
    $path = 'tmp/home-images/'.uniqid('c', true).'.'.pathinfo($name, PATHINFO_EXTENSION);
    $file = UploadedFile::fake()->image($name, $width, $height); // removed with the object
    Storage::disk('local')->put($path, (string) file_get_contents($file->getPathname()));

    return $path;
}
