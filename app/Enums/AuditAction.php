<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Action codes of the admin journal (RB-12). Customer and wholesale codes are added by the stages that need them.
 */
enum AuditAction: string
{
    case RoleCreated = 'role.created';
    case RoleUpdated = 'role.updated';
    case RolePermissionsChanged = 'role.permissions_changed';
    case RoleDeleted = 'role.deleted';
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserRoleChanged = 'user.role_changed';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';
    case UserDeleted = 'user.deleted';
    case WholesaleApplicationCreated = 'wholesale.created';
    case WholesaleApplicationApproved = 'wholesale.approved';
    case WholesaleApplicationRejected = 'wholesale.rejected';
    case WholesaleApplicationReturned = 'wholesale.returned';
    case CustomerUpdated = 'customer.updated';
    case CustomerGroupChanged = 'customer.group_changed';
    case CustomerBlocked = 'customer.blocked';
    case CustomerUnblocked = 'customer.unblocked';
    case CustomerAnonymized = 'customer.anonymized';
    case CustomerCodeResent = 'customer.code_resent';
    case CustomerGroupCreated = 'customer_group.created';
    case CustomerGroupUpdated = 'customer_group.updated';
    case CustomerGroupDeleted = 'customer_group.deleted';
    case CustomerGroupDefaultChanged = 'customer_group.default_changed';
    case ThemeChanged = 'theme.changed';
    case ThemeColorsChanged = 'theme.colors_changed';
    case ThemeFontsChanged = 'theme.fonts_changed';
    case UserTelegramLinked = 'user.telegram_linked';
    case UserTelegramUnlinked = 'user.telegram_unlinked';
    case OrderStatusChanged = 'order.status_changed';
    case OrderCreatedManually = 'order.created_manually';
    case OrderReservationExtended = 'order.reservation_extended';
    case OrderManagerCommentChanged = 'order.manager_comment_changed';
    case OrderManagerChanged = 'order.manager_changed';
    case OrderPaymentRecorded = 'order.payment_recorded';
    case OrderPaymentRefunded = 'order.payment_refunded';
    case OrderPaymentVoided = 'order.payment_voided';
    case PhoneVerificationTest = 'phone_verification.test';
    case SearchSynonymCreated = 'search_synonym.created';
    case SearchSynonymUpdated = 'search_synonym.updated';
    case SearchSynonymDeleted = 'search_synonym.deleted';
    case SearchMissesCleared = 'search_misses.cleared';
    case ProductRelationsChanged = 'product.relations_changed';
    case StockSubscriptionsDeleted = 'stock_subscriptions.deleted';
    case MarketingFeedRebuild = 'marketing.feed_rebuild';
    case MarketingIndexNowCheck = 'marketing.indexnow_check';
    case MarketingIndexNowKey = 'marketing.indexnow_key';
    case OrderDeskSettingsChanged = 'order_desk.settings_changed';
    case ReportsRebuildRequested = 'order_desk.reports_rebuild';
    case OrderCostsBackfillRequested = 'order_desk.costs_backfill';
    case OrderManagersAssignRequested = 'order_desk.managers_assign';
    case ReviewSettingsChanged = 'reviews.settings_changed';
    case ReviewPublished = 'review.published';
    case ReviewRejected = 'review.rejected';
    case ReviewHidden = 'review.hidden';
    case ReviewRestored = 'review.restored';
    case ReviewDeleted = 'review.deleted';
    case ReviewReplied = 'review.replied';
    case ReviewReplyRemoved = 'review.reply_removed';
    case ReviewPhotoRemoved = 'review.photo_removed';
    case DiscountSettingsChanged = 'discounts.settings_changed';
    case DiscountRuleCreated = 'discount_rule.created';
    case DiscountRuleUpdated = 'discount_rule.updated';
    case DiscountRuleEnabled = 'discount_rule.enabled';
    case DiscountRuleDisabled = 'discount_rule.disabled';
    case DiscountRuleArchived = 'discount_rule.archived';
    case DiscountRuleDeleted = 'discount_rule.deleted';
    case ContentSettingsChanged = 'content.settings_changed';
    case BlogPostPublished = 'blog_post.published';
    case BlogPostUnpublished = 'blog_post.unpublished';
    case BlogPostDeleted = 'blog_post.deleted';
    case BlogRubricDeleted = 'blog_rubric.deleted';
    case CollectionCreated = 'collection.created';
    case CollectionUpdated = 'collection.updated';
    case CollectionEnabled = 'collection.enabled';
    case CollectionDisabled = 'collection.disabled';
    case CollectionDeleted = 'collection.deleted';
    case WarehouseSettingsChanged = 'warehouse.settings_changed';
    case StockAdjusted = 'stock.adjusted';
    case StockReceiptPosted = 'stock_receipt.posted';
    case StockReceiptCancelled = 'stock_receipt.cancelled';
    case StockReceiptDeleted = 'stock_receipt.deleted';
    case StocktakePosted = 'stocktake.posted';
    case OrderReturnPosted = 'order_return.posted';
    case OrderReturnCancelled = 'order_return.cancelled';
    case OrderReturnDeleted = 'order_return.deleted';
    case ReengagementSettingsChanged = 'reengagement.settings_changed';
    case MarketingConsentRevokedByStaff = 'marketing_consent.revoked_by_staff';
    case MarketingConsentAddressChecked = 'marketing_consent.address_checked';
    case MarketingDeliveryMarkReset = 'marketing_consent.delivery_mark_reset';
    case MarketingPauseResumed = 'reengagement.pause_resumed';
    case MarketingMailboxTested = 'reengagement.mailbox_tested';
    case SegmentCreated = 'segment.created';
    case SegmentUpdated = 'segment.updated';
    case SegmentDeleted = 'segment.deleted';
    case SegmentExported = 'segment.exported';
    case MailTemplateUpdated = 'mail_template.updated';
    case MailTemplateReset = 'mail_template.reset';
    case MailingStarted = 'mailing.started';
    case MailingPaused = 'mailing.paused';
    case MailingResumed = 'mailing.resumed';
    case MailingCancelled = 'mailing.cancelled';
    case MailingTestSent = 'mailing.test_sent';
    case MailingDeleted = 'mailing.deleted';
    case DeliverySettingsChanged = 'delivery.settings_changed';
    case DeliveryZoneSaved = 'delivery_zone.saved';
    case DeliveryZoneDeleted = 'delivery_zone.deleted';
    case DeliveryZonesImported = 'delivery_zones.imported';
    case ShipmentRegistered = 'shipment.registered';
    /** BN-53. */
    case BundleCompositionChanged = 'bundle.composition_changed';
    case BundlePriceModeChanged = 'bundle.price_mode_changed';
    case BundleDiscountSet = 'bundle.discount_set';
    /** GC-34: gift certificates; the journal holds numbers and amounts, never codes or recipients. */
    case CertificateIssued = 'certificate.issued';
    case CertificateBatchIssued = 'certificate.batch_issued';
    case CertificateBlocked = 'certificate.blocked';
    case CertificateUnblocked = 'certificate.unblocked';
    case CertificateExtended = 'certificate.extended';
    case CertificateAdjusted = 'certificate.adjusted';
    case CertificateVoided = 'certificate.voided';
    case CertificateUpdated = 'certificate.updated';
    case CertificateCodeRevealed = 'certificate.code_revealed';
    /** GC-18, GC-34. */
    case CertificateRedeemedByStaff = 'certificate.redeemed_by_staff';
    case CertificateDetachedByStaff = 'certificate.detached_by_staff';
    case LoyaltySettingsChanged = 'loyalty.settings_changed';
    /** LP-17, LP-30. */
    case LoyaltySpentByStaff = 'loyalty.spent_by_staff';
    case LoyaltyAdjusted = 'loyalty.adjusted';
    /** LP-45. */
    case ReferralApproved = 'referral.approved';
    case ReferralRejected = 'referral.rejected';
    case ReferralBonusRestored = 'referral.bonus_restored';
    /** Stage 35 (TF-16, TF-15, LJ-10, LJ-13). */
    case TwoFactorEnabled = 'two_factor.enabled';
    case TwoFactorDisabled = 'two_factor.disabled';
    case TwoFactorReplaced = 'two_factor.replaced';
    case TwoFactorRecoveryRegenerated = 'two_factor.recovery_regenerated';
    case TwoFactorRecoveryUsed = 'two_factor.recovery_used';
    case TwoFactorReset = 'two_factor.reset';
    case SecuritySettingsChanged = 'security.settings_changed';
    /** NF-173 (stage 36): «Настройки → Интеграции». */
    case IntegrationSettingsChanged = 'integrations.settings_changed';
    /** NF-173 (stage 36): «Настройки → B2B». */
    case B2bSettingsChanged = 'b2b.settings_changed';
    case PriceListCreated = 'price_list.created';
    case PriceListUpdated = 'price_list.updated';
    case PriceListDeleted = 'price_list.deleted';
    case PriceListRowsChanged = 'price_list.rows_changed';
    case PriceListImported = 'price_list.imported';
    case PriceListAssigned = 'price_list.assigned';
    /** CO-09: changes of companies and their members by staff. */
    case CreditAccountChanged = 'credit.account_changed';
    case CreditDueMoved = 'credit.due_moved';
    case CreditLimitOverridden = 'credit.limit_overridden';
    case CompanyUpdated = 'company.updated';
    case CompanyBlocked = 'company.blocked';
    case CompanyUnblocked = 'company.unblocked';
    case CompanyMemberAdded = 'company.member_added';
    case CompanyMemberChanged = 'company.member_changed';
    case CompanyMemberRemoved = 'company.member_removed';
    case CompanyMemberApproved = 'company.member_approved';
    /** API-12: name and abilities, never the value. */
    case ApiTokenCreated = 'api_token.created';
    case ApiTokenUpdated = 'api_token.updated';
    case ApiTokenRevoked = 'api_token.revoked';
    /** IX-02: changes of exchange sources (the address and header are never written). */
    case ExchangeSourceCreated = 'exchange_source.created';
    case ExchangeSourceUpdated = 'exchange_source.updated';
    case ExchangeSourceDeleted = 'exchange_source.deleted';
    /** AR-08: the tag dictionary and the automation rules. */
    case TagCreated = 'tag.created';
    case TagUpdated = 'tag.updated';
    case TagDeleted = 'tag.deleted';
    case AutomationRuleCreated = 'automation_rule.created';
    case AutomationRuleUpdated = 'automation_rule.updated';
    case AutomationRuleDeleted = 'automation_rule.deleted';
    /** Stage 36 (WH-12): changes of webhook addresses. */
    case WebhookCreated = 'webhook.created';
    case WebhookUpdated = 'webhook.updated';
    case WebhookDeleted = 'webhook.deleted';
    case WebhookSecretRotated = 'webhook.secret_rotated';
    case WebhookContactsEnabled = 'webhook.contacts_enabled';
    case WebhookContactsDisabled = 'webhook.contacts_disabled';
    case WebhookDisabled = 'webhook.disabled';
    case WebhookEnabled = 'webhook.enabled';
    case SignInIpsTrimmed = 'security.sign_in_ips_trimmed';
    case StaffUnlocked = 'staff.unlocked';
    case StaffSessionsEnded = 'staff.sessions_ended';
    /** CK-16: the mode or the texts of the cookie banner; no texts in the entry. */
    case CookieSettingsChanged = 'cookies.settings_changed';
    /** HN-01, HN-03: «Настройки → Подсказки» and the marks of the checklist. */
    case HelpSettingsChanged = 'help.settings_changed';

    public function label(): string
    {
        // The codes contain dots, so `__('…actions.role.created')` would look for nested arrays: read the flat map itself.
        $lines = trans('roles.audit.actions');

        return is_array($lines) && is_string($lines[$this->value] ?? null) ? $lines[$this->value] : $this->value;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
