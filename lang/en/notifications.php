<?php

return [
    'inbox' => [
        'deleted' => 'Notification deleted.',
    ],
    'common' => [
        'details' => 'Details',
        'footer' => 'This notification was sent by :app.',
        'brand_tagline' => 'Planning, transactions and accounts',
    ],
    'topics' => [
        'automation_failed' => [
            'topic' => 'Automation failure',
            'subject' => 'Automation pipeline failed',
            'title' => 'Automation pipeline failed',
            'message' => 'One of the automation pipelines requires attention.',
            'cta' => 'Open automations',
            'details' => [
                'pipeline' => 'Pipeline',
                'error_message' => 'Error message',
                'context' => 'Context',
            ],
        ],
        'credit_card_autopay_completed' => [
            'topic' => 'Credit card charge completed',
            'subject' => 'Automatic charge completed for {credit_card_account_name}',
            'title' => 'Automatic charge completed',
            'message' => 'The billing cycle for {credit_card_account_name} was charged successfully for {charged_amount_formatted} on {linked_payment_account_name} on {payment_due_date_formatted}.',
            'cta' => 'Open transactions',
            'details' => [
                'credit_card_account' => 'Credit card',
                'linked_payment_account' => 'Charged account',
                'amount' => 'Amount',
                'payment_due_date' => 'Charge date',
                'cycle_end_date' => 'Cycle close date',
            ],
        ],
        'auth_verify_email' => [
            'topic' => 'Verify email',
            'subject' => 'Verify your email address',
            'title' => 'Verify your email address',
            'message' => 'Please click the button below to verify your email address.',
            'cta' => 'Verify email',
            'details' => [],
        ],
        'auth_reset_password' => [
            'topic' => 'Reset password',
            'subject' => 'Reset your password',
            'title' => 'Reset your password',
            'message' => 'You are receiving this email because we received a password reset request for your account.',
            'cta' => 'Reset password',
            'expire' => 'This link will expire in :count minutes.',
            'details' => [],
        ],
        'auth_email_code' => [
            'verify_email' => [
                'subject' => 'Your verification code',
                'message' => 'Enter this code in the app to verify your email address: :code',
            ],
            'reset_password' => [
                'subject' => 'Your password reset code',
                'message' => 'Enter this code in the app to choose a new password: :code',
            ],
            'expire' => 'This code expires in :count minutes.',
        ],
        'import_completed' => [
            'topic' => 'Import completed',
            'subject' => 'Import completed',
            'title' => 'Import completed',
            'message' => 'Your import completed successfully.',
            'cta' => 'Open import',
            'details' => [
                'import_uuid' => 'Import',
                'filename' => 'File',
                'imported_rows_count' => 'Imported rows',
                'rows_count' => 'Total rows',
            ],
        ],
        'monthly_report_ready' => [
            'topic' => 'Monthly report ready',
            'subject' => 'Monthly report ready',
            'title' => 'Monthly report ready',
            'message' => 'Your monthly report for :period is ready.',
            'cta' => 'Open dashboard',
            'details' => [
                'period' => 'Period',
            ],
        ],
        'recurring_weekly_due_summary' => [
            'topic' => 'Weekly due summary',
            'subject' => 'Recurring items due this week',
            'title' => 'Recurring items due this week',
            'message' => 'Here is a concise summary of the recurring items due soon.',
            'cta' => 'Open dashboard',
            'details' => [],
        ],
        'recurring_monthly_due_summary' => [
            'topic' => 'Start-of-month due summary',
            'subject' => 'Recurring items due at the start of the month',
            'title' => 'Recurring items due at the start of the month',
            'message' => 'Here is a concise summary of the recurring items due in the first days of the month.',
            'cta' => 'Open dashboard',
            'details' => [],
        ],
        'recurring_due_reminders' => [
            'topic' => 'Recurring reminders',
            'description' => 'Notify on the due date; custom advance reminders are configured on each plan.',
            'title' => 'Recurring reminder',
            'message' => 'A recurring entry requires attention.',
            'cta' => 'Open recurring entry',
            'details' => [],
        ],
        'credits_debts_due_reminders' => [
            'topic' => 'Credits and debts reminders',
            'description' => 'Notifications for credits and debts that are due soon or overdue.',
            'title' => 'Credit/debt reminder',
            'message' => 'A credit or debt requires attention.',
            'cta' => 'Open credit/debt',
            'details' => [],
        ],
        'welcome_after_verification' => [
            'topic' => 'Welcome',
            'subject' => 'Welcome to Soamco Budget',
            'title' => 'Welcome to Soamco Budget',
            'message' => 'Welcome {user.full_name}, thank you for signing up. I hope Soamco Budget will be useful to help you keep your personal budget under control.',
            'cta' => 'Open dashboard',
            'details' => [],
        ],
        'account_invitation' => [
            'topic' => 'Account sharing invitation',
            'subject' => '{inviter_name} invited you to share an account on Soamco Budget',
            'title' => 'You received an invitation',
            'message' => "{inviter_name} invited you to access the account \"{account_name}\" on Soamco Budget.\n\nAssigned access level: {invitation_role_label}\n\nOpen the link below to accept the invitation and complete access to the account.\n\n{invitation_expiry_notice}\n\nIf you were not expecting this email, you can ignore it.",
            'cta' => 'Accept invitation',
            'expiry_notice' => 'This invitation expires on :date.',
        ],
    ],
    'recurring_summaries' => [
        'intro' => 'Recurring summary for :window.',
        'item' => '- :date · :title · :amount',
        'fallback_label' => 'Untitled recurring entry',
        'windows' => [
            'weekly' => 'the week from :start to :end',
            'monthly' => 'the first days of the month, from :start to :end',
        ],
    ],
    'reminders' => [
        'daily_expense' => [
            'body' => "A little reminder 💜 Don't forget to log today's expenses!",
        ],
        'cta' => [
            'open' => 'Open details',
        ],
        'recurring' => [
            'fallback_description' => 'Untitled recurring entry',
            'variable_amount_due' => [
                'title' => 'Enter the actual amount',
                'body' => '":description" is due today. Open the recurring plan and update the actual amount for this occurrence.',
            ],
            'manual' => [
                'title' => 'Recurring entry to record',
                'body' => '":description" is due today for :amount. Record it when the movement happens.',
            ],
            'manual_upcoming' => [
                'title' => 'Upcoming recurring entry to record',
                'body' => '":description" is due on :date for :amount. Record it when the movement happens.',
            ],
            'automatic' => [
                'title' => 'Upcoming automatic recurring entry',
                'body' => '":description" is scheduled on :date for :amount.',
            ],
            'overdue' => [
                'title' => 'Overdue recurring entry',
                'body' => '":description" was due on :date for :amount.',
            ],
        ],
        'credits_debts' => [
            'credit' => [
                'due' => [
                    'title' => 'Credit to collect',
                    'body' => '":description" from :reference is due on :date. Remaining: :remaining of :total.',
                    'body_without_reference' => '":description" is due on :date. Remaining: :remaining of :total.',
                ],
                'overdue' => [
                    'title' => 'Overdue credit',
                    'body' => '":description" was due on :date. You still need to collect :remaining.',
                ],
            ],
            'debt' => [
                'due' => [
                    'title' => 'Debt to pay',
                    'body' => '":description" is due on :date. Remaining: :remaining of :total.',
                ],
                'overdue' => [
                    'title' => 'Overdue debt',
                    'body' => '":description" was due on :date. You still need to pay :remaining.',
                ],
            ],
        ],
    ],
];
