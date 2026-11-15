<?php

/*
| Shop side of the CRM Website group (S6 pass 2): home slider, product tabs, news / cases, information pages.
*/
return [
    'slider' => [
        'label' => 'Offers',
        'slide_of' => 'Slide :current of :count',
        'previous' => 'Previous slide',
        'next' => 'Next slide',
        'go_to' => 'Show slide :number',
        'pause' => 'Pause',
        'play' => 'Play',
    ],
    'picks' => ['title' => 'Pick for your business'],
    'types' => ['news' => 'News', 'article' => 'Article', 'case' => 'Client case'],
    'types_plural' => ['news' => 'News', 'article' => 'Articles'],
    'industries' => [
        'retail' => 'Retail',
        'warehouse' => 'Warehouse',
        'pharmacy' => 'Pharmacy',
        'manufacturing' => 'Manufacturing',
        'logistics' => 'Logistics',
        'other' => 'Other',
    ],
    'news' => [
        'title' => 'News and articles',
        'lead' => 'New arrivals, company news and practical guides on labelling and retail equipment.',
        'meta' => 'MyLabel news and articles: new equipment, labels and ribbons, and practical guides.',
        'filter' => 'Show',
        'all' => 'All',
        'empty' => 'Nothing published yet.',
        'home_title' => 'News and articles',
        'all_link' => 'All news',
    ],
    'cases' => [
        'title' => 'Our clients’ projects',
        'lead' => 'How businesses in Uzbekistan automate their warehouses, shops and production with our equipment.',
        'meta' => 'MyLabel client projects: barcode scanning, labelling and retail automation in practice.',
        'filter' => 'Industry',
        'all' => 'All industries',
        'empty' => 'No projects published yet.',
        'home_title' => 'Our clients’ projects',
        'all_link' => 'All projects',
    ],
    'read' => 'Read',
    'more' => 'Show more',
    'count' => '{0} Nothing found|{1} :count item|[2,*] :count items',
    'minutes' => '{1} :count min read|[2,*] :count min read',
    'nav' => ['warranty' => 'Warranty and service', 'privacy' => 'Privacy policy'],
    'new_tab' => '(opens in a new tab)',
    'theme_preview' => [
        'bar' => 'Theme preview: :theme. Only you see it.',
        'close' => 'Close preview',
    ],
];
