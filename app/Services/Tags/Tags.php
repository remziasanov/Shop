<?php

declare(strict_types=1);

namespace App\Services\Tags;

use App\Enums\AuditAction;
use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Models\Customer;
use App\Models\CustomerTag;
use App\Models\Order;
use App\Models\OrderTag;
use App\Models\Tag;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AR-02: the only writer of the tag dictionary and of the tags of requests and customers. The dictionary needs
 * `tags.manage`; putting and removing a tag needs `orders.update` or `customers.update` (RB-11: checked here).
 * The tags of a request are part of its outside representation, so a change moves `updated_at` (API-06).
 */
final class Tags
{
    public const LIMIT_PER_KIND = 50;

    public const NAME_LENGTH = 40;

    private const CHUNK = 500;

    public function __construct(
        private readonly TagFeatures $features,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  kind, name, tone, position
     */
    public function create(User $actor, array $data): Tag
    {
        $this->authorize($actor, 'tags.manage');
        $kind = $this->kind($data['kind'] ?? null);

        if (Tag::query()->where('kind', $kind->value)->count() >= self::LIMIT_PER_KIND) {
            $this->fail('name', __('automation.tags.errors.limit', ['limit' => self::LIMIT_PER_KIND]));
        }

        $tag = Tag::query()->create(['kind' => $kind] + $this->values($data, $kind));
        $this->audit->record(AuditAction::TagCreated, $actor, $tag, ['name' => $tag->name]);

        return $tag;
    }

    /**
     * The tag of a ready-made rule (AR-09): the existing one of that name, else a new one.
     */
    public function ensure(User $actor, TagKind $kind, string $name, TagTone $tone): Tag
    {
        $existing = Tag::query()->where('kind', $kind->value)->get()->first(fn (Tag $tag): bool => mb_strtolower($tag->name) === mb_strtolower($name));

        if ($existing !== null) {
            return $existing;
        }

        if (! $this->permissions->allows($actor, 'tags.manage')) {
            throw new AuthorizationException;
        }

        if (Tag::query()->where('kind', $kind->value)->count() >= self::LIMIT_PER_KIND) {
            $this->fail('name', __('automation.tags.errors.limit', ['limit' => self::LIMIT_PER_KIND]));
        }

        $tag = Tag::query()->create(['kind' => $kind, 'name' => $name, 'tone' => $tone]);
        $this->audit->record(AuditAction::TagCreated, $actor, $tag, ['name' => $tag->name]);

        return $tag;
    }

    /**
     * @param  array<string, mixed>  $data  name, tone, position
     */
    public function update(User $actor, Tag $tag, array $data): Tag
    {
        $this->authorize($actor, 'tags.manage');
        $values = $this->values($data + ['name' => $tag->name, 'tone' => $tag->tone, 'position' => $tag->position], $tag->kind, $tag->id);
        $renamed = $values['name'] !== $tag->name;

        DB::transaction(function () use ($actor, $tag, $values, $renamed): void {
            $tag->fill($values)->save();

            if ($renamed && $tag->kind === TagKind::Order) {
                $this->touchTagged($tag);
            }

            $this->audit->record(AuditAction::TagUpdated, $actor, $tag, ['name' => $tag->name]);
        });

        return $tag;
    }

    public function delete(User $actor, Tag $tag): void
    {
        $this->authorize($actor, 'tags.manage');

        DB::transaction(function () use ($actor, $tag): void {
            if ($tag->kind === TagKind::Order) {
                $this->touchTagged($tag);
            }

            $this->audit->record(AuditAction::TagDeleted, $actor, $tag, ['name' => $tag->name]);
            $tag->delete();
        });
    }

    /**
     * «Поставить / снять метку» for the chosen records.
     *
     * @param  list<int>  $subjectIds  ids of orders or customers, by the kind
     * @param  list<int>  $tagIds
     * @return int how many records changed
     */
    public function apply(User $actor, TagKind $kind, array $subjectIds, array $tagIds, bool $put): int
    {
        $this->authorizeChange($actor, $kind);
        $tagIds = $this->tagIds($kind, $tagIds);
        $changed = 0;

        if ($tagIds === [] || $subjectIds === []) {
            return 0;
        }

        foreach (array_chunk(array_values(array_unique($subjectIds)), self::CHUNK) as $chunk) {
            $changed += DB::transaction(fn (): int => count($put
                ? $this->insert($kind, $chunk, $tagIds, $actor->id, null)
                : $this->remove($kind, $chunk, $tagIds)));
        }

        return $changed;
    }

    /**
     * The card field: the record gets exactly these tags.
     *
     * @param  list<int>  $tagIds
     */
    public function set(User $actor, Order|Customer $subject, array $tagIds): void
    {
        $kind = $subject instanceof Order ? TagKind::Order : TagKind::Customer;
        $this->authorizeChange($actor, $kind);
        $wanted = $this->tagIds($kind, $tagIds);

        DB::transaction(function () use ($actor, $subject, $kind, $wanted): void {
            $current = array_map(intval(...), $this->pivot($kind)->where($this->column($kind), $subject->id)->pluck('tag_id')->all());
            $remove = array_values(array_diff($current, $wanted));

            if ($remove !== []) {
                $this->remove($kind, [$subject->id], $remove);
            }

            if (($add = array_values(array_diff($wanted, $current))) !== []) {
                $this->insert($kind, [$subject->id], $add, $actor->id, null);
            }
        });
    }

    /**
     * AR-04 `add_tag`: the tag of a rule.
     *
     * @return bool whether the tag was put now (false: the record had it)
     */
    public function putByRule(Order|Customer $subject, Tag $tag, int $ruleId): bool
    {
        return $this->insert($tag->kind, [$subject->id], [$tag->id], null, $ruleId) !== [];
    }

    /** CA-17: an anonymized customer loses the tags. */
    public function forgetCustomer(int $customerId): void
    {
        CustomerTag::query()->where('customer_id', $customerId)->delete();
    }

    /**
     * @return array<int, string> tag names by id, in the order of the dictionary
     */
    public function options(TagKind $kind): array
    {
        /** @var array<int, string> $options */
        $options = Tag::query()->where('kind', $kind->value)->orderBy('position')->orderBy('name')->pluck('name', 'id')->all();

        return $options;
    }

    public function mayChange(User $user, TagKind $kind): bool
    {
        return $this->features->enabled() && $this->permissions->allows($user, $kind === TagKind::Order ? 'orders.update' : 'customers.update');
    }

    private function authorizeChange(User $actor, TagKind $kind): void
    {
        if (! $this->mayChange($actor, $kind)) {
            throw new AuthorizationException;
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->features->enabled() || ! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  list<int>  $subjectIds
     * @param  list<int>  $tagIds
     * @return list<int> ids of the records that got a tag
     */
    private function insert(TagKind $kind, array $subjectIds, array $tagIds, ?int $userId, ?int $ruleId): array
    {
        $column = $this->column($kind);
        $existing = [];

        foreach ($this->pivot($kind)->whereIn($column, $subjectIds)->whereIn('tag_id', $tagIds)->get([$column, 'tag_id']) as $row) {
            $existing[$row->getAttribute($column).':'.$row->getAttribute('tag_id')] = true;
        }

        $known = $kind === TagKind::Order
            ? Order::query()->whereKey($subjectIds)->pluck('id')->all()
            : Customer::query()->whereKey($subjectIds)->whereNull('anonymized_at')->pluck('id')->all();
        $rows = [];
        $changed = [];

        foreach ($known as $id) {
            foreach ($tagIds as $tagId) {
                if (! isset($existing[$id.':'.$tagId])) {
                    $rows[] = [$column => (int) $id, 'tag_id' => $tagId, 'added_by_user_id' => $userId, 'automation_rule_id' => $ruleId, 'created_at' => now()];
                    $changed[(int) $id] = (int) $id;
                }
            }
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->pivot($kind)->insertOrIgnore($chunk);
        }

        $this->touch($kind, array_values($changed));

        return array_values($changed);
    }

    /**
     * @param  list<int>  $subjectIds
     * @param  list<int>  $tagIds
     * @return list<int> ids of the records that lost a tag
     */
    private function remove(TagKind $kind, array $subjectIds, array $tagIds): array
    {
        $column = $this->column($kind);
        $changed = array_map(intval(...), $this->pivot($kind)->whereIn($column, $subjectIds)->whereIn('tag_id', $tagIds)->distinct()->pluck($column)->all());

        if ($changed !== []) {
            $this->pivot($kind)->whereIn($column, $changed)->whereIn('tag_id', $tagIds)->delete();
            $this->touch($kind, $changed);
        }

        return $changed;
    }

    /**
     * @param  list<int>  $ids
     */
    private function touch(TagKind $kind, array $ids): void
    {
        if ($kind === TagKind::Order && $ids !== []) {
            DB::table('orders')->whereIn('id', $ids)->update(['updated_at' => now()]);
        }
    }

    private function touchTagged(Tag $tag): void
    {
        DB::table('orders')->whereIn('id', DB::table('order_tag')->select('order_id')->where('tag_id', $tag->id))->update(['updated_at' => now()]);
    }

    /**
     * @return Builder<OrderTag>|Builder<CustomerTag>
     */
    private function pivot(TagKind $kind): Builder
    {
        return $kind === TagKind::Order ? OrderTag::query() : CustomerTag::query();
    }

    private function column(TagKind $kind): string
    {
        return $kind === TagKind::Order ? 'order_id' : 'customer_id';
    }

    /**
     * @param  list<int|string>  $tagIds
     * @return list<int> those that exist and are of this kind
     */
    private function tagIds(TagKind $kind, array $tagIds): array
    {
        return array_values(array_map(intval(...), Tag::query()->where('kind', $kind->value)->whereKey($tagIds)->pluck('id')->all()));
    }

    private function kind(mixed $value): TagKind
    {
        $kind = $value instanceof TagKind ? $value : TagKind::tryFrom((string) $value);

        return $kind ?? $this->fail('kind', __('automation.tags.errors.kind'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, tone: TagTone, position: int}
     */
    private function values(array $data, TagKind $kind, ?int $except = null): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
            $this->fail('name', __('automation.tags.errors.name', ['max' => self::NAME_LENGTH]));
        }

        // Compared in PHP: SQLite and MySQL differ on the case of Cyrillic letters.
        $taken = Tag::query()->where('kind', $kind->value)->when($except !== null, fn ($query) => $query->whereKeyNot($except))->pluck('name')
            ->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name));

        if ($taken) {
            $this->fail('name', __('automation.tags.errors.unique'));
        }

        $tone = $data['tone'] ?? null;
        $tone = $tone instanceof TagTone ? $tone : TagTone::tryFrom((string) $tone);

        return [
            'name' => $name,
            'tone' => $tone ?? $this->fail('tone', __('automation.tags.errors.tone')),
            'position' => max(0, (int) ($data['position'] ?? 0)),
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }
}
