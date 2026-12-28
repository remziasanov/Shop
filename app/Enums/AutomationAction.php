<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-04: the whole list of actions of a rule.
 */
enum AutomationAction: string
{
    case NotifyTelegram = 'notify_telegram';
    case NotifyEmail = 'notify_email';
    case AddTag = 'add_tag';
    case AssignManager = 'assign_manager';
    case SendWebhook = 'send_webhook';
}
