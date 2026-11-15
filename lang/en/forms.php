<?php

/*
| Shop lead forms (S5): "Get a quote" and "Request a call" modals, the service center page with the repair request,
| the custom label printing page, "Become a dealer", the Telegram channel block, and the staff Telegram notice.
*/

return [
    'close_dialog' => 'Close the window',
    'phone_hint' => '+998 and 9 digits. A manager contacts you on this number.',

    'fields' => [
        'name' => 'Your name',
        'phone' => 'Phone number',
        'consent' => 'Consent',
        'need' => 'What you need',
        'company' => 'Company name',
        'stir' => 'STIR (INN)',
        'comment' => 'Comment',
        'device_model' => 'Brand and model',
        'serial' => 'Serial number',
        'fault' => 'Fault or task',
        'roll_width' => 'Roll width',
        'label_height' => 'Label height',
        'columns' => 'Labels across',
        'core' => 'Core',
        'material' => 'Material',
        'quantity' => 'Quantity',
    ],

    'errors' => [
        'columns' => 'Labels across: from :min to :max.',
        'core' => 'Core: a number from :min to :max mm.',
    ],

    'offer' => [
        'title' => 'Get a quote',
        'intro' => 'Tell us what you need — a manager works out the prices and sends a commercial offer. Nothing is paid.',
        'need' => 'What do you need?',
        'need_hint' => 'For example: 3 label printers, 5 barcode scanners and 100 rolls of 58×40 labels a month.',
        'include' => 'Also include the items in my quote list',
        'submit' => 'Request a quote',
        'done_title' => 'Your request has been received',
        'done_text' => 'A manager contacts you during working hours and sends a commercial offer.',
        'prefill_model' => 'Labels / parts for :model',
    ],

    'callback' => [
        'title' => 'Request a call',
        'intro' => 'Leave your number — a manager calls you back.',
        'comment' => 'What is it about?',
        'submit' => 'Call me back',
        'hours' => 'Working hours: :hours',
        'done_title' => 'Thank you! We will call you',
        'done_text' => 'A manager calls you back during working hours.',
    ],

    'service' => [
        'title' => 'Service for scanners, mobile computers and printers',
        'meta' => 'Repair of barcode scanners, mobile computers, label and receipt printers and scales; printhead replacement; 1C setup.',
        'lead' => 'We repair barcode scanners, mobile computers, label and receipt printers and label scales, replace printheads and set equipment up with 1C and "Asl belgisi". Zebra, Honeywell, Datalogic, TSC, Godex, Citizen, Urovo and more.',
        'to_form' => 'Request a repair',
        'what' => 'What we do',
        'cards' => [
            'repair' => ['title' => 'Repair', 'points' => ['Scanners and mobile computers: screen, battery, scan engine', 'Label and receipt printers, scales', 'The price is agreed with you first']],
            'head' => ['title' => 'Printhead and roller replacement', 'points' => ['Original and compatible printheads in stock', 'Platen roller replacement', 'Calibration and test print']],
            'setup' => ['title' => 'Setup and integration', 'points' => ['Connecting mobile computers to 1C warehouse software', 'Label templates (BarTender, ZebraDesigner)', '"Asl belgisi" marking roll-out']],
        ],
        'flow_title' => 'How a repair goes',
        'flow' => [
            ['title' => 'Intake', 'text' => 'Model, serial number and fault are recorded'],
            ['title' => 'Diagnosis', 'text' => 'We find the cause and check the warranty'],
            ['title' => 'Price agreed', 'text' => 'No work starts until you approve'],
            ['title' => 'Repair', 'text' => 'Parts come from stock when needed'],
            ['title' => 'Return', 'text' => 'You get the device back, tested'],
        ],
        'form_title' => 'Repair request',
        'device_model' => 'Brand and model',
        'device_model_placeholder' => 'For example: Zebra ZD421t',
        'serial' => 'Serial number',
        'serial_hint' => 'On the label underneath or on the back of the device (S/N). We check the warranty by it.',
        'fault' => 'Fault or task',
        'fault_hint' => 'For example: labels print faint or striped, the scanner does not read codes, the mobile computer does not connect to 1C.',
        'submit' => 'Send the request',
        'done_title' => 'Request received',
        'done_text' => 'A service manager contacts you during working hours.',
        'warranty_title' => 'Warranty',
        'warranty_text' => 'We check the warranty of devices bought from us by the serial number. Without warranty we tell you the repair price first.',
        'contact_title' => 'Service center',
    ],

    'custom' => [
        'title' => 'Custom label printing',
        'crumb' => 'Custom labels',
        'meta' => 'Labels with your logo, text, barcode or QR code in the size and material you need. A manager sends the layout and the price.',
        'lead' => 'Labels with a logo, text, barcode or QR code — in the size and material you need. Send a request: a manager sends the layout and the price. Nothing is paid now.',
        'form_title' => 'Label request',
        'size' => 'Size and layout, mm',
        'quantity' => 'Quantity, labels',
        'quantity_hint' => 'An estimate is fine.',
        'comment' => 'Comment',
        'comment_hint' => 'For example: kept in a fridge, a barcode on every label, no design yet.',
        'submit' => 'Send the request',
        'done_title' => 'Request received',
        'done_text' => 'A manager sends you the layout and the price.',
        'how_title' => 'How it works',
        'how' => ['You send a request', 'A manager sends the layout and the price', 'You approve the layout', 'We print and deliver'],
        'stock_title' => 'Need a standard size?',
        'stock_text' => 'Popular sizes are in stock and can go straight into a quote.',
    ],

    'dealer' => [
        'tag' => 'Partner programme',
        'title' => 'Become a dealer or software integrator',
        'points' => ['Dealer and integrator prices in commercial offers', 'A personal manager and technical help on projects', 'Sign up in the Telegram bot in 3 minutes'],
        'button' => 'Become a partner in Telegram',
        // Without a configured assistant bot the button opens the call-back form (S5 QA low): no mention of Telegram.
        'points_callback' => ['Dealer and integrator prices in commercial offers', 'A personal manager and technical help on projects', 'Leave your number and a manager calls you back'],
        'button_callback' => 'Become a partner',
        'partner_link' => 'Become a partner',
        'opens_telegram' => '(opens Telegram)',
        'prefill' => 'I would like dealer / integrator prices.',
    ],

    'newsletter' => [
        'title' => 'Be the first to hear about new products and marking news',
        'text' => 'Subscribe to our Telegram channel.',
        'button' => 'Subscribe on Telegram',
        'footer_link' => 'Telegram channel',
    ],

    'telegram' => [
        'new_lead' => "🔔 New website request: <b>:kind</b>\n\nFrom: :name, :phone\n:client\n\n:text\n\nTake it in the CRM:\n:url",
        'known_client' => 'Known client: :company',
        'new_contact' => 'Not a known client',
    ],
];
