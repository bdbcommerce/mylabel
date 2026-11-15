<?php

return [
    'registration_rejection' => [
        'verify' => 'We could not verify the company. Check the STIR and send the application again.',
        'not_business' => 'Sorry, we only work with businesses.',
        'duplicate' => 'You are already registered. If you have questions, write to us on our main Telegram account.',
    ],

    'login_code' => "Your CRM login code: <b>:code</b>\n\nIt is valid for :minutes minutes. If you did not request it, ignore this message — nobody can sign in without the code.",
    'help' => 'Hi! This bot sends login codes for the Reseller CRM. To connect it, open your profile in the CRM and press "Connect Telegram".',
    'link_expired' => 'This link has expired or was already used. Open your profile in the CRM and press "Connect Telegram" again.',
    'share_phone' => 'Hello, :name! Tap the button below to share your phone number and finish connecting your CRM account.',
    'share_phone_button' => '📱 Share my phone number',
    'not_own_contact' => 'Please share your own phone number using the button below, not someone else\'s contact.',
    'already_linked' => 'This phone number or Telegram account is already connected to another CRM user. Ask an administrator for help.',
    'linked' => "Done, :name! ✅ Your Telegram is connected.\n\nYou can now sign in to the CRM with your mobile number — login codes will arrive here.",
    'offer_accepted' => "✅ The client accepted offer <b>:offer</b> via the customer link.\n\nClient: :company\nTotal: :total\nAccepted by: :name, :phone\n\nOrder <b>:order</b> was created (status New). Accept it in the CRM to reserve stock:\n:url",

    /*
    | Assistant bot: the greeting sent from the main account, client onboarding and registration notices.
    */
    'assistant' => [
        'greeting' => "Hello, :name! 👋 Thank you for your message — our manager will answer here soon.\n\nTo register as a client or partner and follow your requests, open our assistant: :link",
        'greeting_button' => 'Open the assistant',
        'ask_contact' => "Welcome! 👋 To continue, tap the button below to share your phone number. We use it to recognise you.\n\nTyping the number by hand doesn't work — please use the button.",
        'use_button_for_phone' => 'Please use the «📱 Share my phone number» button below — typed numbers are not accepted.',
        'staff_number' => 'This number belongs to a staff account. Connect Telegram from your profile in the CRM instead.',
        'phone_verified' => 'Thank you, :name! ✅ Your phone number is confirmed.',
        'open_registration' => 'Now fill in a short registration form: your name, the company\'s STIR and what the company does.',
        'registration_pending' => 'Your registration is under consideration. We will write to you here as soon as it is reviewed.',
        'registration_rejected_retry' => 'Your previous registration was not approved. You can open the form and send it again.',
        'welcome_back' => 'Welcome, :name! Open the app to see your sections.',
        'open_mini_app_button' => '📝 Open the app',
        'approved' => "Good news, :name! 🎉 Your registration for <b>:company</b> is approved.\n\nOpen the app to get started.",
        'rejected' => "Dear :name, unfortunately we could not approve your registration for <b>:company</b>.\n\nIf you think this is a mistake, write to us on our main Telegram account — we will gladly help.",
        'rejected_reason' => 'Reason: :reason',
    ],

    'company_types' => [
        'buyer' => 'Buyer',
        'supplier' => 'Supplier',
        'transport' => 'Transport company',
        'other' => 'Other',
    ],

    'registration' => [
        'unnamed_company' => 'Company (STIR :stir)',
    ],

    /*
    | Mini App API messages.
    */
    'mini_app' => [
        'invalid_init_data' => 'Open this page from the Telegram bot: the request could not be verified.',
        'section_forbidden' => 'This section is not available for your account.',
        'already_member' => 'You are already a contact of the company with this STIR.',
        'stir_format' => 'The STIR must be exactly 9 digits.',
        'cannot_submit' => [
            'phone_required' => 'First share your phone number in the bot, then open the form again.',
            'pending' => 'Your registration is already under consideration.',
            'staff' => 'Staff accounts cannot register as clients.',
        ],
        'fields' => [
            'full_name' => 'full name',
            'stir' => 'STIR',
            'company_types' => 'company type',
            'company_name' => 'company name',
        ],
    ],

    /*
    | CRM side (read-only conversations, on-demand files, leads).
    */
    'crm' => [
        'sources' => [
            'main_profile' => 'Main account',
            'bot' => 'Assistant bot',
        ],
        'message_types' => [
            'text' => 'Text',
            'photo' => 'Photo',
            'document' => 'Document',
            'voice' => 'Voice message',
            'video' => 'Video',
            'audio' => 'Audio',
            'sticker' => 'Sticker',
            'location' => 'Location',
            'contact' => 'Contact',
            'other' => 'Other',
        ],
        'conversations' => [
            'title' => 'Telegram chats',
            'intro' => 'Chats with the main account and the assistant bot. Read-only: reply in Telegram.',
            'search' => 'Name, @username or phone',
            'all' => 'All',
            'empty_title' => 'No chats yet',
            'empty_hint' => 'Messages to the main account and the assistant bot appear here.',
            'no_match' => 'No chats match these filters.',
            'clear_filters' => 'Clear filters',
            'messages_count' => '{1} :count message|[2,*] :count messages',
            'columns' => [
                'person' => 'Person',
                'source' => 'Channel',
                'last_message' => 'Last message',
                'messages' => 'Messages',
                'last_activity' => 'Last activity',
            ],
            'link' => [
                'client' => 'Client',
                'lead' => 'Lead',
                'unknown' => 'Not linked',
            ],
            'conversation' => 'Conversation',
            'show_earlier' => 'Show earlier messages',
            'no_messages' => 'No messages in this chat.',
            'read_only' => 'Read-only. Reply to this person in Telegram.',
            'open_in_telegram' => 'Open chat in Telegram',
            'details' => 'Details',
            'name' => 'Name',
            'username' => 'Username',
            'phone' => 'Phone',
            'phone_verified' => 'verified',
            'language' => 'Telegram language',
            'telegram_id' => 'Telegram id',
            'crm_user' => 'CRM contact',
            'lead' => 'Lead',
            'main_account' => 'Main account',
            'first_message' => 'Chat started',
            'last_activity' => 'Last activity',
            'sent_by_bot' => 'Bot message',
            'sent_automatically' => 'Automatic message',
            'sent_by_company' => 'Sent from the company account',
            'edited' => 'edited',
            'deleted' => 'Deleted in Telegram',
            'open_file' => 'Open file',
            'file_too_big' => 'Too large to open here (over 20 MB)',
            'open_map' => 'Open map',
            'unsupported' => 'Unsupported message (:kind)',
            'open_lead' => 'Open lead',
            'registration' => 'Registration',
            'new_messages' => 'New messages',
            'unread' => 'Unread',
            'unread_count' => '{1} :count unread message|[2,*] :count unread messages',
            'opening' => 'Opening…',
            'file_opened' => 'Download started.',
            'file_gone' => 'File no longer available in Telegram.',
            'file_unreachable' => 'Telegram could not be reached. Try again in a minute.',
            'open_in_telegram_short' => 'Open in Telegram',
            'events' => [
                'registration_submitted' => 'Registration submitted: :company',
                'registration_approved' => 'Registration approved by :name: :company',
                'registration_rejected' => 'Registration rejected by :name: :company.',
                'reason' => 'Reason: :reason',
                'lead_converted' => 'Lead converted: :company',
                'lead_lost' => 'Lead marked as lost by :name.',
            ],
            'duration' => ':seconds s',
        ],
        'lead_note' => 'Telegram: :username (id :id). Wrote to the main account.',
        'file_too_big' => 'This file is larger than 20 MB: Telegram does not let bots download it. Open it in Telegram on the main account.',
        'file_unavailable' => 'Telegram no longer has this file (it is too old or was deleted).',
        'file_unreachable' => 'Telegram could not be reached. Try again in a minute.',
    ],

];
