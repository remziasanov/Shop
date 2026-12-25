<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\ExportType;
use App\Enums\PromoFailure;
use App\Enums\PromoType;
use App\Exceptions\SegmentException;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\CustomerSegments\Pages\CreateCustomerSegment;
use App\Filament\Resources\CustomerSegments\Pages\EditCustomerSegment;
use App\Filament\Resources\CustomerSegments\Pages\ListCustomerSegments;
use App\Filament\Resources\CustomerSegments\Pages\ViewCustomerSegment;
use App\Filament\Resources\CustomerSegments\RelationManagers\MembersRelationManager;
use App\Filament\Resources\CustomerSegments\Support\SegmentFormData;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Jobs\ExportSegmentCustomers;
use App\Jobs\RecalculateCustomerStats;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\Export;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Promo\PersonalPromoIssuer;
use App\Services\Promo\PersonalPromoSpec;
use App\Services\Promo\PromoBatchService;
use App\Services\Promo\PromoCodeSaver;
use App\Services\Segments\SegmentService;
use App\Settings\ReengagementSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/*
 * SG-07…SG-11, SG-13, SG-14: the admin pages, export and promo codes of segments.
 */

beforeEach(function (): void {
    marketingSettings(['segments_enabled' => true, 'mailings_enabled' => false, 'consent_enabled' => false]);
});

/** @param  list<Customer>  $members */
function segmentOf(array $members, string $name = 'demo'): CustomerSegment
{
    $segment = CustomerSegment::factory()->create(['name' => $name]);
    DB::table('customer_segments')->where('id', $segment->id)->update(['build_no' => 1, 'members_count' => count($members), 'built_at' => now()]);

    foreach ($members as $customer) {
        DB::table('customer_segment_members')->insert(['segment_id' => $segment->id, 'customer_id' => $customer->id, 'build_no' => 1]);
    }

    return $segment->refresh();
}

function limitedCode(?CustomerSegment $segment = null, ?Customer $owner = null): PromoCode
{
    $code = PromoCode::factory()->create();
    $code->groups()->sync(PromoCode::defaultGroupIds());
    $code->forceFill(['segment_id' => $segment?->id, 'customer_id' => $owner?->id])->save();

    return $code->fresh();
}

it('applies a segment code to members only, without naming the segment (SG-10)', function (): void {
    [$member, $other] = [Customer::factory()->create(), Customer::factory()->create()];
    $segment = segmentOf([$member]);
    $code = limitedCode($segment);
    $lines = [pline(100_00)];

    expect(evaluatePromo($lines, $code, retailPromoViewer($member))->isApplied())->toBeTrue()
        ->and(evaluatePromo($lines, $code, retailPromoViewer($other))->failure)->toBe(PromoFailure::GroupNotAllowed)
        ->and(evaluatePromo($lines, $code, retailPromoViewer($other))->message)->toBe(__('promo.messages.group_not_allowed'))
        ->and(evaluatePromo($lines, $code, guestPromoViewer())->message)->toBe(__('promo.messages.only_registered'));

    // Still limited with segments switched off.
    marketingSettings(['segments_enabled' => false]);

    expect(evaluatePromo($lines, $code, retailPromoViewer($other))->isApplied())->toBeFalse()
        ->and(evaluatePromo($lines, $code, retailPromoViewer($member))->isApplied())->toBeTrue();
});

it('adds one query for a segment code and none for others (NF-118)', function (): void {
    $member = Customer::factory()->create();
    $segment = segmentOf([$member]);
    $count = function (PromoCode $code) use ($member): int {
        $code->load(['targets']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        evaluatePromo([pline(100_00)], $code, retailPromoViewer($member));

        return count(DB::getQueryLog());
    };

    expect($count(limitedCode($segment)) - $count(limitedCode()))->toBe(1)
        ->and($count(limitedCode(owner: $member)) - $count(limitedCode()))->toBe(0);
});

it('issues a personal code that only its owner can use, in a hidden system batch (SG-11)', function (): void {
    [$owner, $other] = [Customer::factory()->create(), Customer::factory()->create()];
    $issuer = app(PersonalPromoIssuer::class);
    $spec = new PersonalPromoSpec('demo cart', 'cart-', PromoType::Percent, '10', 7);
    $code = $issuer->issue($owner, $spec);
    $second = $issuer->issue($other, $spec);
    $batch = PromoCodeBatch::query()->sole();

    expect($code->code)->toStartWith('CART-')
        ->and([$code->customer_id, $code->usage_limit, $code->batch_id])->toBe([$owner->id, 1, $batch->id])
        ->and([$batch->is_system, $batch->count, $batch->generated])->toBe([true, 2, 2])
        ->and($second->code)->not->toBe($code->code)
        ->and(evaluatePromo([pline(100_00)], $code, retailPromoViewer($owner))->isApplied())->toBeTrue()
        ->and(evaluatePromo([pline(100_00)], $code, retailPromoViewer($other))->failure)->toBe(PromoFailure::GroupNotAllowed)
        ->and(evaluatePromo([pline(100_00)], $code, guestPromoViewer())->failure)->toBe(PromoFailure::OnlyRegistered)
        ->and(app(PromoBatchService::class)->applyTemplate($batch, ['type' => 'percent', 'value' => '99']))->toBe(0)
        ->and($code->fresh()->value)->toBe('10.00');

    $this->actingAs(User::factory()->admin()->create());
    $public = limitedCode();

    Livewire::test(ListPromoCodes::class)
        ->assertCanSeeTableRecords([$public])
        ->assertCanNotSeeTableRecords([$code, $second])
        ->filterTable('personal', true)
        ->assertCanSeeTableRecords([$public, $code, $second]);
});

it('keeps a restriction when the field is hidden and copies it to a duplicate (SG-10)', function (): void {
    $segment = segmentOf([]);
    $code = limitedCode($segment);
    $saver = app(PromoCodeSaver::class);
    marketingSettings(['segments_enabled' => false]);

    $state = $saver->formState($code);
    unset($state['segment_id']);
    $saver->save($code, $state);
    $copy = $saver->duplicate($code->fresh(), 'COPY-1234');

    expect($code->fresh()->segment_id)->toBe($segment->id)->and($copy->segment_id)->toBe($segment->id);

    // A batch template without the field keeps the restriction of the batch.
    $batch = PromoCodeBatch::factory()->create(['template' => ['type' => 'percent', 'value' => '5', 'segment_id' => $segment->id]]);
    app(PromoBatchService::class)->applyTemplate($batch, ['type' => 'percent', 'value' => '7']);

    expect($batch->fresh()->template['segment_id'])->toBe($segment->id);
});

it('shows the promo field only while segments are on (SG-01, SG-10)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(CreatePromoCode::class)->assertFormFieldExists('segment_id')->assertFormFieldVisible('segment_id');

    marketingSettings(['segments_enabled' => false]);
    Livewire::test(CreatePromoCode::class)->assertFormFieldHidden('segment_id');
});

it('answers 404 and hides the filter and the card line while segments are off (SG-01)', function (): void {
    $customer = Customer::factory()->create();
    $segment = segmentOf([$customer], 'demo visible');
    $this->actingAs(User::factory()->admin()->create());

    $this->get(CustomerSegmentResource::getUrl('index'))->assertOk();
    Livewire::test(ListCustomers::class)->assertTableFilterVisible('segment');
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertSee('demo visible');

    marketingSettings(['segments_enabled' => false]);

    foreach (['index' => [], 'create' => [], 'view' => ['record' => $segment], 'edit' => ['record' => $segment]] as $page => $parameters) {
        $this->get(CustomerSegmentResource::getUrl($page, $parameters))->assertNotFound();
    }

    Livewire::test(ListCustomers::class)->assertTableFilterHidden('segment');
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertDontSee('demo visible');
});

it('closes every page and action by its right (NF-116)', function (): void {
    $segment = segmentOf([]);
    $manager = User::factory()->manager()->create();
    $this->actingAs($manager);

    $this->get(CustomerSegmentResource::getUrl('index'))->assertOk();
    $this->get(CustomerSegmentResource::getUrl('create'))->assertForbidden();
    $this->get(CustomerSegmentResource::getUrl('edit', ['record' => $segment]))->assertForbidden();
    Livewire::test(ListCustomerSegments::class)->assertActionHidden('presets')->assertActionHidden('recalculate');
    Livewire::test(ViewCustomerSegment::class, ['record' => $segment->id])
        ->assertActionHidden('export')->assertActionHidden('rebuild')->assertActionHidden('delete');

    expect(fn () => app(ExportManager::class)->request(ExportType::SegmentCustomers, ['segment_id' => $segment->id], $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ExportManager::class)->request(ExportType::SegmentCustomers, ['segment_id' => $segment->id], null))->toThrow(AuthorizationException::class)
        ->and(Export::query()->count())->toBe(0);
});

it('creates and edits a segment through the form with rubles and counts before saving (SG-07)', function (): void {
    Customer::factory()->count(2)->create();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateCustomerSegment::class)
        ->fillForm(['name' => 'demo form', 'conditions' => [['type' => 'consent', 'consent_value' => 'none']]])
        ->call('countMembers')
        ->assertSee(__('segments.preview.count', ['count' => 2]))
        ->call('create')
        ->assertHasNoFormErrors();

    $segment = CustomerSegment::query()->sole();

    expect($segment->conditions)->toEqual([['type' => 'consent', 'value' => 'none']])->and($segment->members_count)->toBe(2);

    Livewire::test(EditCustomerSegment::class, ['record' => $segment->id])
        ->fillForm(['conditions' => [['type' => 'orders_total', 'total_from' => '30000', 'total_to' => '50000,50']]])
        ->call('save')
        ->assertHasNoFormErrors();

    // MySQL does not keep the key order of a JSON object.
    expect($segment->fresh()->conditions)->toEqual([['type' => 'orders_total', 'from' => 3_000_000, 'to' => 5_000_050]]);

    $all = [
        ['type' => 'registered', 'mode' => 'between', 'from' => '2026-01-01', 'to' => '2026-02-01'],
        ['type' => 'registered', 'mode' => 'within', 'days' => 5],
        ['type' => 'last_order', 'mode' => 'before', 'days' => 90],
        ['type' => 'orders_count', 'from' => 0, 'to' => 0],
        ['type' => 'bought_product', 'product_ids' => [3], 'days' => 10],
        ['type' => 'has_telegram', 'value' => false],
        ['type' => 'channel', 'channels' => ['web']],
        ['type' => 'group', 'group_ids' => [1]],
    ];

    expect(SegmentFormData::toStored(SegmentFormData::toForm($all)))->toEqual($all);
});

it('lists segments with few queries (NF-118) and shows the members with rights only (SG-08)', function (): void {
    $customer = Customer::factory()->create(['name' => 'Member Person']);
    $segment = segmentOf([$customer]);

    foreach (range(1, 10) as $i) {
        segmentOf([$customer], 'demo '.$i);
    }

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListCustomerSegments::class)->assertOk();
    $queries = collect(DB::getQueryLog())->reject(fn (array $q): bool => preg_match('/"(settings|users|roles|role_permissions)"/', $q['query']) === 1);
    DB::disableQueryLog();

    expect($queries->count())->toBeLessThanOrEqual(8);

    Livewire::test(MembersRelationManager::class, ['ownerRecord' => $segment, 'pageClass' => ViewCustomerSegment::class])
        ->assertCanSeeTableRecords([$customer]);
    Livewire::test(ListCustomers::class)->filterTable('segment', $segment->id)->assertCanSeeTableRecords([$customer]);

    expect(MembersRelationManager::canViewForRecord($segment, ViewCustomerSegment::class))->toBeTrue();
    $this->actingAs(staffWith(['segments.view']));

    expect(MembersRelationManager::canViewForRecord($segment, ViewCustomerSegment::class))->toBeFalse();
});

it('exports the members with escaped formulas, journals it and limits the download (SG-09, SG-13)', function (): void {
    Storage::fake('local');
    $customer = Customer::factory()->create(['name' => '=HYPERLINK("x")', 'email' => 'demo@example.test']);
    $customer->forceFill(['marketing_email_at' => now()])->save();
    $blocked = Customer::factory()->blocked()->create();
    $segment = segmentOf([$customer, $blocked]);
    $admin = User::factory()->admin()->create();

    $export = app(ExportManager::class)->request(ExportType::SegmentCustomers, ['segment_id' => $segment->id], $admin);

    $reader = new Reader;
    $reader->open(Storage::disk('local')->path($export->file_path));
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }

    $reader->close();

    expect($export->rows)->toBe(1)->and($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('\'=HYPERLINK("x")')
        ->and($rows[1][2])->toStartWith("'+7")
        ->and($rows[1][8])->toBe(__('segments.export.yes'))
        ->and($rows[1][10])->toBe(__('segments.export.no'));

    $entry = AdminAuditEntry::query()->where('action', AuditAction::SegmentExported->value)->sole();

    expect($entry->data)->toBe(['name' => 'demo', 'members' => 1])->and(json_encode($entry->data))->not->toContain('example.test');

    expect(Gate::forUser($admin)->allows('download', $export))->toBeTrue()
        ->and(Gate::forUser(staffWith(['exports.view']))->allows('download', $export))->toBeFalse()
        ->and(Gate::forUser(User::factory()->manager()->create())->allows('download', $export))->toBeFalse();

    // A larger export is built by ExportSegmentCustomers.
    config(['shop.export_sync_limit' => 0]);
    Queue::fake();
    $queued = app(ExportManager::class)->request(ExportType::SegmentCustomers, ['segment_id' => $segment->id], $admin);
    Queue::assertPushed(ExportSegmentCustomers::class, fn (ExportSegmentCustomers $job): bool => $job->exportId === $queued->id);
    (new ExportSegmentCustomers($queued->id))->handle(app(ExportManager::class));

    expect($queued->fresh()->rows)->toBe(1);

    marketingSettings(['segments_enabled' => false]);

    expect(Gate::forUser($admin)->allows('download', $export))->toBeFalse();
});

it('refuses to delete a segment that a code, a chain or a mailing uses (SG-13)', function (): void {
    $segment = segmentOf([]);
    $code = limitedCode($segment);
    $admin = User::factory()->admin()->create();

    expect(fn () => app(SegmentService::class)->delete($admin, $segment))->toThrow(SegmentException::class);

    $code->delete();
    marketingSettings(['segments_enabled' => true, 'chains_enabled' => true, 'chain_winback_enabled' => true, 'chain_options' => ['winback' => ['segment_id' => $segment->id]]]);

    expect(fn () => app(SegmentService::class)->delete($admin, $segment))->toThrow(SegmentException::class);

    marketingSettings(['segments_enabled' => true, 'chains_enabled' => false]);
    app(SegmentService::class)->delete($admin, $segment);

    expect(CustomerSegment::query()->count())->toBe(0)->and(DB::table('customer_segment_members')->count())->toBe(0);
});

it('shows the segments tab of the settings (NF-115)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Queue::fake();

    Livewire::test(ManageReengagementSettings::class)
        ->assertSee(__('reengagement.settings.tabs.segments'))
        ->fillForm(['segments_enabled' => false])->call('save')->assertHasNoFormErrors();

    expect(app(ReengagementSettings::class)->refresh()->segments_enabled)->toBeFalse();
    Queue::assertNotPushed(RecalculateCustomerStats::class);

    // Switching on brings the figures up to date.
    Livewire::test(ManageReengagementSettings::class)->fillForm(['segments_enabled' => true])->call('save')->assertHasNoFormErrors();
    Queue::assertPushed(RecalculateCustomerStats::class);
});
