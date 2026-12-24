<?php

declare(strict_types=1);

require_once __DIR__.'/../../../Support/telegram_miniapp.php';
require_once __DIR__.'/../../../Support/blog.php';

use App\Models\Category;
use App\Models\TelegramAccount;
use App\Services\Telegram\MiniApp\TelegramStartParamResolver;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

/** Stage 28 in the Mini App: start_param blog, b_{id}, k_{id} (BL-15, CL-16), share buttons and «О магазине». */
beforeEach(function (): void {
    Cache::flush();
    $this->withoutVite();
    connectTelegramBot(['miniapp_enabled' => true]);
    $this->account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $this->withSession(tgSession($this->account));
});

function tgContentStart(string $param): TestResponse
{
    return test()->withSession([TelegramMode::START_KEY => $param])->get('/tg/start');
}

it('opens the blog, an article and a collection (BL-15, CL-16, review of PR #86)', function (): void {
    enableBlog();
    colEnable();
    $post = article(['slug' => 'kak']);
    $collection = colRules(['new_days' => 30], ['slug' => 'leto']);

    tgContentStart('blog')->assertRedirect(route('blog.index'));
    tgContentStart('b_'.$post->id)->assertRedirect(route('blog.show', 'kak'));
    tgContentStart('k_'.$collection->id)->assertRedirect(route('collections.show', 'leto'));
});

it('leads home with a message for unknown, hidden or switched-off targets', function (): void {
    $draft = article(['published_at' => now()->addDay()]);
    $off = colRules(['new_days' => 30], ['is_active' => false]);
    $on = colRules(['new_days' => 30]);
    $visible = article();
    $unavailable = function (string $param): void {
        tgContentStart($param)->assertRedirect(route('home'))->assertSessionHas(TelegramStartParamResolver::NOTICE_KEY, 'Страница недоступна');
    };

    // Both features off.
    foreach (['blog', 'b_'.$visible->id, 'k_'.$on->id] as $param) {
        $unavailable($param);
    }

    enableBlog();
    colEnable();

    foreach (['b_'.$draft->id, 'b_999999', 'k_'.$off->id, 'k_999999'] as $param) {
        $unavailable($param);
    }
});

it('offers «Поделиться» on an article and a collection, not on a category (BL-15, CL-16)', function (): void {
    enableBlog();
    colEnable();
    $post = article(['slug' => 'kak']);
    $collection = colRules(['new_days' => 30], ['slug' => 'leto']);
    sellable();

    $this->get('/blog/kak')->assertOk()->assertSee('startapp=b_'.$post->id, false)->assertSee('data-tg-share-button', false);
    $this->get('/collections/leto')->assertOk()->assertSee('data-tg-share-button', false);
    $this->get(route('catalog.category', Category::query()->value('slug')))->assertOk()->assertDontSee('data-tg-share-button', false);
});

it('links the blog from «О магазине» while there is something to read (BL-15)', function (): void {
    $this->get('/tg/about')->assertOk()->assertDontSee('data-tg-blog', false);

    enableBlog();
    $this->get('/tg/about')->assertDontSee('data-tg-blog', false);

    article();
    $this->get('/tg/about')->assertSee('data-tg-blog', false)->assertSee(route('blog.index'), false);
});
