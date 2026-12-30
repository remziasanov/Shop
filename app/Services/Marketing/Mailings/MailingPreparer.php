<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingAudience;
use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\SegmentBuildStart;
use App\Enums\SegmentBuildState;
use App\Exceptions\MailingException;
use App\Models\Customer;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use App\Models\PromoLink;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Promo\PersonalPromoIssuer;
use App\Services\Promo\PromoBatchService;
use App\Services\Segments\SegmentBuilder;
use App\Services\Segments\SegmentReferences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The preparation of a started mailing (ML-16): the segment is built anew, the recipients are written into the outbox in
 * ranges of 1000 customers, the personal codes are issued in batches and the system links are made; then the mailing
 * is sending. Every part can be repeated: the dedupe key, the code on the row and the links by address make no
 * duplicates. The state is kept on the mailing; a newer token stops an older chain of jobs.
 */
final class MailingPreparer
{
    public const STEP_SEGMENT = 'segment';

    public const STEP_WAIT = 'wait';

    public const STEP_RECIPIENTS = 'recipients';

    public const STEP_CODES = 'codes';

    public const STEP_LINKS = 'links';

    public const STEP_FINISH = 'finish';

    /** `subject_type` of the rows: the channels of one mailing share the personal code. */
    public const SUBJECT_TYPE = 'mailing';

    /** Customer ids per INSERT … SELECT. */
    public const RANGE = 1000;

    public const CODE_BATCH = 500;

    /** A job that issues codes ends after this long, so that the service jobs of the queue get their turn. */
    private const CODE_SECONDS = 10;

    /** How long a segment build is waited for. */
    private const WAIT_MINUTES = 60;

    private const WAIT_SECONDS = 20;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly MailingRecipients $recipients,
        private readonly MailingLinks $links,
        private readonly MailingCodes $codes,
        private readonly MailingFigures $figures,
        private readonly PersonalPromoIssuer $issuer,
        private readonly SegmentBuilder $segments,
        private readonly SegmentReferences $references,
    ) {}

    /**
     * Works until the deadline.
     *
     * @return int|null seconds after which to continue, null when there is nothing more to do
     */
    public function step(int $mailingId, string $token, float $deadline): ?int
    {
        // ML-13: a switched-off feature leaves the mailing as it is; `shop:mailings` picks it up when it is on again.
        if (! $this->features->isEnabled(MarketingMessageKind::Mailing)) {
            return null;
        }

        while (($mailing = $this->live($mailingId, $token)) !== null) {
            try {
                $delay = null;

                match ($mailing->prepare_state['step'] ?? null) {
                    self::STEP_SEGMENT => $this->startSegment($mailing, $token),
                    self::STEP_WAIT => $delay = $this->waitForSegment($mailing, $token),
                    self::STEP_RECIPIENTS => $this->insertRecipients($mailing, $token),
                    self::STEP_CODES => $delay = $this->issueCodes($mailing, $token, $deadline),
                    self::STEP_LINKS => $this->createLinks($mailing, $token),
                    default => $this->finish($mailing, $token),
                };
            } catch (MailingException|InvalidArgumentException $e) {
                $this->fail($mailingId, $token, $e->getMessage());

                return null;
            }

            if ($delay !== null) {
                return $delay;
            }

            // Out of time and still preparing: the next job goes on.
            if (microtime(true) >= $deadline) {
                return $this->live($mailingId, $token) === null ? null : 0;
            }
        }

        return null;
    }

    /**
     * The mailing goes back to the drafts: nothing of the preparation is kept and the reason is shown on its card.
     */
    public function fail(int $mailingId, string $token, string $reason): void
    {
        DB::transaction(function () use ($mailingId, $token, $reason): void {
            $mailing = $this->locked($mailingId, $token);

            if ($mailing === null) {
                return;
            }

            MarketingMessage::query()->where('mailing_id', $mailing->id)->update(['status' => MarketingMessageStatus::Cancelled->value]);
            $this->codes->deactivateUnsent($mailing->id);
            MarketingMessage::query()->where('mailing_id', $mailing->id)->delete();
            PromoLink::query()->where('mailing_id', $mailing->id)->where('is_system', true)->delete();
            $mailing->forceFill([
                'status' => MailingStatus::Draft,
                'started_by' => null,
                'started_at' => null,
                'prepare_state' => ['error' => mb_substr($reason, 0, 500)],
                'version' => $mailing->version + 1,
            ])->save();
        });
    }

    private function startSegment(Mailing $mailing, string $token): void
    {
        if ($mailing->audience !== MailingAudience::Segment) {
            $this->advance($mailing->id, $token, ['step' => self::STEP_RECIPIENTS]);

            return;
        }

        $segment = $mailing->segment()->first();
        $this->references->forget();

        if (! $this->features->segments()) {
            throw new MailingException(__('mailings.errors.segments_disabled'));
        }

        if ($segment === null) {
            throw new MailingException(__('mailings.errors.segment'));
        }

        if ($this->references->needsFix($segment)) {
            throw new MailingException(__('mailings.errors.segment_broken'));
        }

        // Before the build starts: a small one may be over at once.
        $this->advance($mailing->id, $token, ['step' => self::STEP_WAIT, 'requested_at' => now()->startOfSecond()->toIso8601String()]);
        $started = $this->segments->start($segment);

        if (in_array($started, [SegmentBuildStart::Disabled, SegmentBuildStart::Broken], true)) {
            throw new MailingException(__('mailings.errors.segment_broken'));
        }
    }

    private function waitForSegment(Mailing $mailing, string $token): ?int
    {
        $segment = $mailing->segment()->first();
        $requested = CarbonImmutable::parse((string) ($mailing->prepare_state['requested_at'] ?? now()->toIso8601String()));

        if ($segment === null || $segment->build_state === SegmentBuildState::Failed) {
            throw new MailingException(__('mailings.errors.build_failed'));
        }

        if ($requested->lt(now()->subMinutes(self::WAIT_MINUTES))) {
            throw new MailingException(__('mailings.errors.build_failed'));
        }

        if ($segment->build_state === SegmentBuildState::Idle) {
            if ($segment->built_at !== null && $segment->built_at->gte($requested)) {
                $this->advance($mailing->id, $token, ['step' => self::STEP_RECIPIENTS]);

                return null;
            }

            // The build was stopped (the segment was saved, segments were off): ask again, later.
            $this->advance($mailing->id, $token, ['step' => self::STEP_SEGMENT]);

            return self::WAIT_SECONDS;
        }

        $this->advance($mailing->id, $token, []);

        return self::WAIT_SECONDS;
    }

    /**
     * One range of one channel.
     */
    private function insertRecipients(Mailing $mailing, string $token): void
    {
        $index = (int) ($mailing->prepare_state['channel'] ?? 0);
        $after = (int) ($mailing->prepare_state['after'] ?? 0);
        $channel = isset($mailing->channels[$index]) ? MarketingChannel::from($mailing->channels[$index]) : null;

        if ($channel === null) {
            $people = MarketingMessage::query()->where('mailing_id', $mailing->id)->distinct()->count('customer_id');

            if ($people > MailingRecipients::MAX) {
                throw new MailingException(__('mailings.errors.too_many_recipients', ['count' => $people, 'max' => MailingRecipients::MAX]));
            }

            if ($mailing->promo_mode === MailingPromoMode::Personal && $people > PromoBatchService::MAX_COUNT) {
                throw new MailingException(__('mailings.errors.too_many_codes', ['count' => $people, 'max' => PromoBatchService::MAX_COUNT]));
            }

            $this->advance($mailing->id, $token, ['step' => self::STEP_CODES]);

            return;
        }

        if ($after >= (int) Customer::query()->max('id')) {
            $this->advance($mailing->id, $token, ['channel' => $index + 1, 'after' => 0]);

            return;
        }

        // INSERT … SELECT reads rows that senders may be changing: a deadlock is tried again.
        DB::transaction(function () use ($mailing, $token, $channel, $after): void {
            if ($this->locked($mailing->id, $token) === null) {
                return;
            }

            $key = DB::getDriverName() === 'sqlite' ? '? || customers.id || ?' : 'concat(?, customers.id, ?)';
            // One moment for every row of the mailing.
            $created = $mailing->started_at ?? now();
            $select = $this->recipients->on($this->recipients->built($mailing), $mailing, $channel)
                ->where('customers.id', '>', $after)
                ->where('customers.id', '<=', $after + self::RANGE)
                ->toBase()
                ->select([])
                ->selectRaw('?, ?, customers.id, ?, ?, ?, '.$key.', ?, ?, ?, ?, ?, ?', [
                    MarketingMessageKind::Mailing->value, $channel->value, $mailing->id, self::SUBJECT_TYPE, $mailing->id,
                    'mailing:'.$mailing->id.':', ':'.$channel->value,
                    MarketingMessageKind::Mailing->priority(), MarketingMessageStatus::Queued->value, 0,
                    $mailing->scheduled_at, $created, $created,
                ]);

            DB::table('marketing_messages')->insertOrIgnoreUsing([
                'kind', 'channel', 'customer_id', 'mailing_id', 'subject_type', 'subject_id', 'dedupe_key',
                'priority', 'status', 'attempts', 'not_before', 'created_at', 'updated_at',
            ], $select);
            $this->advance($mailing->id, $token, ['after' => $after + self::RANGE]);
        }, 3);
    }

    /**
     * One batch of codes per job.
     *
     * @return int|null 0 to go on in a new job, null when the step is over (or the mailing is not ours)
     */
    private function issueCodes(Mailing $mailing, string $token, float $deadline): ?int
    {
        $deadline = min($deadline, microtime(true) + self::CODE_SECONDS);
        $rows = $mailing->promo_mode !== MailingPromoMode::Personal ? collect() : MarketingMessage::query()
            ->where('mailing_id', $mailing->id)->where('status', MarketingMessageStatus::Queued->value)->whereNull('promo_code_id')
            ->orderBy('id')->limit(self::CODE_BATCH)->get();

        if ($rows->isEmpty()) {
            $this->advance($mailing->id, $token, ['step' => self::STEP_LINKS]);

            return null;
        }

        $spec = $this->codes->spec($mailing);
        $customers = Customer::query()->whereKey($rows->pluck('customer_id')->all())->get()->keyBy('id');

        foreach ($rows as $row) {
            $customer = $customers->get($row->customer_id);

            // A cancelled mailing gets no more codes: the row lock makes the two wait for each other.
            $done = DB::transaction(function () use ($mailing, $token, $row, $customer, $spec): bool {
                if ($this->locked($mailing->id, $token) === null) {
                    return false;
                }

                if ($customer !== null) {
                    $this->issuer->issueForMessage($row, $customer, $spec);
                }

                return true;
            });

            if (! $done) {
                return null;
            }

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        $this->advance($mailing->id, $token, []);

        return 0;
    }

    private function createLinks(Mailing $mailing, string $token): void
    {
        DB::transaction(function () use ($mailing, $token): void {
            if ($this->locked($mailing->id, $token) !== null) {
                $this->links->create($mailing);
                $this->advance($mailing->id, $token, ['step' => self::STEP_FINISH]);
            }
        });
    }

    private function finish(Mailing $mailing, string $token): void
    {
        DB::transaction(function () use ($mailing, $token): void {
            $locked = $this->locked($mailing->id, $token);

            if ($locked === null) {
                return;
            }

            $count = MarketingMessage::query()->where('mailing_id', $locked->id)->count();
            $locked->forceFill(['status' => MailingStatus::Sending, 'recipients_count' => $count, 'prepare_state' => null, 'version' => $locked->version + 1]);

            // Nobody was left to write to: the mailing is over at once.
            if ($count === 0) {
                $locked->forceFill(['status' => MailingStatus::Sent, 'finished_at' => now(), 'totals' => $this->figures->journal($locked)]);
            }

            $locked->save();
        });
    }

    private function live(int $mailingId, string $token): ?Mailing
    {
        $mailing = Mailing::query()->find($mailingId);

        return $mailing !== null && $mailing->status === MailingStatus::Preparing && ($mailing->prepare_state['token'] ?? null) === $token ? $mailing : null;
    }

    private function locked(int $mailingId, string $token): ?Mailing
    {
        $mailing = Mailing::query()->whereKey($mailingId)->lockForUpdate()->first();

        return $mailing !== null && $mailing->status === MailingStatus::Preparing && ($mailing->prepare_state['token'] ?? null) === $token ? $mailing : null;
    }

    /**
     * Writes the state with a new sign of life.
     *
     * @param  array<string, mixed>  $changes
     */
    private function advance(int $mailingId, string $token, array $changes): void
    {
        DB::transaction(function () use ($mailingId, $token, $changes): void {
            $mailing = $this->locked($mailingId, $token);
            $mailing?->forceFill(['prepare_state' => $changes + ['beat' => now()->toIso8601String()] + ($mailing->prepare_state ?? [])])->save();
        });
    }
}
