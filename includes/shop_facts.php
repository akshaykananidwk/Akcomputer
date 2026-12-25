<?php
// The owner's shop facts for the website and Google (given in chat, 25 Dec 2026), filled in once
// after an update. Only empty settings are filled (or the old default hours), so anything the owner
// has already typed in Settings is kept, and the owner can change all of it later in
// Settings -> Online Store -> Shop facts and Items -> Website text. Own shop only, never a tenant shop.

function shop_facts_once() {
    if (setting('shop_facts_v1') === '1') return;
    if (function_exists('tenant_active') && tenant_active()) return;
    $phones = preg_replace('/\D/', '', (string)setting('wa_shop_number', '') . ' ' . implode(' ', array_column(all('SELECT phone FROM companies'), 'phone')));
    if (strpos($phones, '9978123146') === false) { set_setting('shop_facts_v1', '1'); return; }   // not AK Computer's own database

    $fill = function ($key, $value, array $alsoReplace = []) {
        $cur = trim((string)setting($key, ''));
        if ($cur === '' || in_array($cur, $alsoReplace, true)) set_setting($key, $value);
    };
    $fill('store_hours', 'Mo-Su 09:00-22:00', ['Mo-Sa 09:00-20:00']);   // open every day, Sunday too, 9 AM to 10 PM
    $fill('store_founded', '2013');
    $fill('store_owner', 'Akshay Kanani');
    $fill('store_gstin', '24JHVPD9382M1ZA');
    $gbp = 'https://share.google/JkMB4CdBIugAwp7Lw';   // the Google Business Profile "AK COMPUTERS"
    $fill('store_map_url', $gbp);
    $sa = array_values(array_filter(array_map('trim', explode("\n", (string)setting('store_same_as', '')))));
    if (!in_array($gbp, $sa, true)) { $sa[] = $gbp; set_setting('store_same_as', implode("\n", array_slice($sa, 0, 10))); }
    $fill('store_about', "The shop is run by Akshay Kanani with a team of technicians: Kartikbhai Parmar, Rajbhai Chudasama, Bhaveshbhai Rana and Khetaba Sumaniya.\n"
        . "We are an authorised dealer for Dell, HP, Jio and CP PLUS, and we install CP PLUS CCTV cameras.\n"
        . "Our team has done CCTV and computer work for hotels in Devbhumi Dwarka, including Lemon Tree Hotel, Lotus Hotel and Bapu's Hotel, and for many smaller hotels and shops in Dwarka.");
    $fill('svc_info_cctv-installation', "2 camera setup: about ₹13,000 – ₹14,000\n4 camera setup: about ₹18,000 – ₹19,000\n8 camera setup: about ₹30,000 – ₹35,000\nCameras: CP PLUS (we are an authorised CP PLUS dealer)\nHotels we have worked for: Lemon Tree Hotel, Lotus Hotel, Bapu's Hotel and many smaller hotels in Dwarka");
    $fill('svc_info_laptop-repair', "Checking charge: ₹500\nMost repairs: the same day\nWhen a part has to be ordered: 4–5 days");
    $fill('svc_info_computer-repair', "Formatting / Windows installation: ₹500\nWhen a part has to be ordered: 4–5 days");
    $fill('svc_info_software-installation', "Formatting / Windows installation: ₹500");
    $fill('svc_info_printer-repair', "Printer repair charge: ₹500\nParts, if needed: quoted before we fit them");

    try {
        // the shop is in the shopping centre at Tinbatti Chowk (Ambuja Nagar is the godown)
        q("UPDATE companies SET address = REPLACE(address, 'Shreeji Shopping Center, Near City Palace Hotel', 'Shreeji Shopping Center, Tinbatti Chowk, Near City Palace Hotel')
           WHERE address LIKE '%Shreeji Shopping Center, Near City Palace Hotel%' AND address NOT LIKE '%Tinbatti%'");
        // spelling the owner asked to fix
        q("UPDATE items SET name = 'Camera Fitting Charge' WHERE name = 'Camera Fiting charge'");
        q("UPDATE items SET name = REPLACE(REPLACE(name, 'Fiting', 'Fitting'), 'fiting', 'fitting') WHERE name LIKE '%fiting%'");
    } catch (Throwable $e) { log_activity('shop_facts_once_failed', $e->getMessage()); }
    set_setting('shop_facts_v1', '1');
    log_activity('shop_facts_once', 'website shop facts filled in');
}
