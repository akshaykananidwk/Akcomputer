<?php
// Built-in captcha for the public forms (customer & dealer login / register,
// OTP sending, forgot password, QR register, reviews) - never on staff login.
// The code lives only in the session, works once and expires in 10 minutes,
// so a script cannot reuse or guess it. Needs no outside service or key.
// Without the GD image library it falls back to a small sum ("7 + 4").

const CAPTCHA_TTL = 600;

/** Cloudflare Turnstile, when the owner saved both keys (Settings → Store); else the built-in code. */
function captcha_turnstile() { return setting('turnstile_site_key') !== '' && setting('turnstile_secret') !== ''; }

function captcha_gd() { return function_exists('imagecreatetruecolor') && function_exists('imagepng'); }

/** A fresh code for this form (kept in the session). Returns what to show. */
function captcha_new($form) {
    if (captcha_gd()) {
        $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $code = '';
        for ($i = 0; $i < 5; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
        $show = $code;
    } else {
        $a = random_int(2, 9); $b = random_int(1, 9); $code = (string)($a + $b); $show = "$a + $b";
    }
    $_SESSION['captcha'][$form] = ['c' => $code, 't' => time()];
    return $show;
}

/** The picture for captcha.php: letters drawn wavy over lines and dots. */
function captcha_png($code) {
    $w = 170; $h = 56; $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 246, 247, 251));
    for ($i = 0; $i < 7; $i++) imageline($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($im, random_int(150, 210), random_int(150, 210), random_int(150, 210)));
    $x = 10;
    foreach (str_split($code) as $ch) {
        $g = imagecreatetruecolor(12, 18); $bg = imagecolorallocate($g, 246, 247, 251); imagefill($g, 0, 0, $bg); imagecolortransparent($g, $bg);
        imagechar($g, 5, 1, 1, $ch, imagecolorallocate($g, random_int(10, 90), random_int(10, 60), random_int(60, 140)));
        $sw = random_int(24, 30); $sh = random_int(34, 42);
        imagecopyresampled($im, $g, $x, random_int(2, $h - $sh - 2), 0, 0, $sw, $sh, 12, 18);
        imagedestroy($g); $x += $sw + random_int(0, 4);
    }
    for ($i = 0; $i < 3; $i++) imageline($im, 0, random_int(10, $h - 10), $w, random_int(10, $h - 10), imagecolorallocate($im, random_int(60, 120), random_int(60, 120), random_int(90, 160)));
    for ($i = 0; $i < 260; $i++) imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), imagecolorallocate($im, random_int(80, 200), random_int(80, 200), random_int(80, 200)));
    ob_start(); imagepng($im); imagedestroy($im); return ob_get_clean();
}

/** The box shown in a form: picture (or sum), refresh, answer field, a hidden trap box for robots. */
function captcha_field($form) {
    $form = preg_replace('/[^a-z_]/', '', $form);
    $trap = '<input type="text" name="cap_hp" value="" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px">';
    if (captcha_turnstile()) {
        static $js = false; $tag = $js ? '' : '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'; $js = true;
        return '<div class="field cap" style="margin-bottom:12px"><div class="cf-turnstile" data-sitekey="' . e(setting('turnstile_site_key')) . '" data-action="' . e($form) . '"></div>' . $tag . $trap . '</div>';
    }
    if (captcha_gd()) {
        $src = base_url('captcha.php?f=' . $form . '&r=' . bin2hex(random_bytes(4)));
        $pic = '<img src="' . e($src) . '" width="170" height="56" alt="Security code picture" style="border-radius:10px;border:1px solid #d8dce6;background:#f6f7fb" data-cap-img>'
             . '<button type="button" aria-label="New picture" title="New picture" style="border:0;background:none;font-size:22px;cursor:pointer;padding:6px" onclick="var i=this.previousElementSibling;i.src=i.src.replace(/&r=\w+/,\'\')+\'&r=\'+Math.random().toString(36).slice(2)">↻</button>';
        $lab = 'Type the letters you see';
    } else {
        $pic = '<b style="font-size:20px;letter-spacing:2px">' . e(captcha_new($form)) . ' = ?</b>';
        $lab = 'Answer the sum';
    }
    return '<div class="field cap" style="display:flex;flex-direction:column;gap:6px;margin-bottom:12px"><label for="cap_' . e($form) . '">Security check — ' . $lab . '</label>'
         . '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">' . $pic . '</div>'
         . '<input type="text" id="cap_' . e($form) . '" name="captcha" required autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="8" inputmode="' . (captcha_gd() ? 'text' : 'numeric') . '" placeholder="' . (captcha_gd() ? 'e.g. K7M2P' : 'e.g. 11') . '">'
         . $trap . '</div>';
}

/** '' when the answer is right, else the message to show. The code works only once. */
function captcha_error($form) {
    $s = $_SESSION['captcha'][$form] ?? null;
    unset($_SESSION['captcha'][$form]);
    if (trim((string)post('cap_hp')) !== '') return 'Please try again.';          // a robot filled the hidden box
    if (captcha_turnstile()) return captcha_turnstile_ok((string)post('cf-turnstile-response')) ? '' : 'Please complete the security check and try again.';
    if (!$s || time() - (int)$s['t'] > CAPTCHA_TTL) return 'The security code expired - please type the new one.';
    $ans = strtoupper(preg_replace('/\s+/', '', (string)post('captcha')));
    return $ans !== '' && hash_equals((string)$s['c'], $ans) ? '' : 'The security code is wrong - please type the new one.';
}

/** Asks Cloudflare whether this Turnstile answer is real (server side, with the secret key). */
function captcha_turnstile_ok($token) {
    if ($token === '' || strlen($token) > 2048 || !function_exists('curl_init')) return false;
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => setting('turnstile_secret'), 'response' => $token, 'remoteip' => client_ip()])]);
    $r = json_decode((string)curl_exec($ch), true); curl_close($ch);
    return !empty($r['success']);
}
