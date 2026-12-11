<?php
if (!defined('ABSPATH')) exit;

/** Automatic mail-provider setup for UA Web Finder. */
function cmsf_smtp_defaults() {
    return ['enabled'=>0,'provider'=>'','host'=>'','port'=>465,'encryption'=>'ssl','username'=>'','password'=>''];
}
function cmsf_smtp_settings() {
    $saved = get_option('cmsf_smtp_settings', []);
    return wp_parse_args(is_array($saved) ? $saved : [], cmsf_smtp_defaults());
}

/**
 * Discover outgoing SMTP settings from the email domain.
 * Order: provider-hosted autoconfig, Mozilla ISPDB, MX-provider ISPDB,
 * then conservative common-hostname guesses.
 */
function cmsf_smtp_parse_autoconfig($xml, $email) {
    if (!function_exists('simplexml_load_string')) return [];
    $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    if (!$doc || empty($doc->emailProvider->outgoingServer)) return [];
    $out = [];
    foreach ($doc->emailProvider->outgoingServer as $server) {
        if ((string)($server['type'] ?? '') !== 'smtp') continue;
        $host = trim((string)$server->hostname);
        $port = (int)$server->port;
        $socket = strtoupper(trim((string)$server->socketType));
        $user = trim((string)$server->username);
        $user = str_replace(['%EMAILADDRESS%','%EMAILLOCALPART%','%EMAILDOMAIN%'], [
            $email, strstr($email, '@', true), substr(strrchr($email, '@') ?: '', 1)
        ], $user);
        $encryption = in_array($socket, ['SSL','SSL/TLS'], true) ? 'ssl' : (in_array($socket, ['STARTTLS','TLS'], true) ? 'tls' : 'none');
        if ($host && $port > 0) $out[] = ['host'=>$host,'port'=>$port,'encryption'=>$encryption,'username'=>$user ?: $email];
    }
    return $out;
}

function cmsf_smtp_fetch_autoconfig($url, $email) {
    $url = add_query_arg('emailaddress', rawurlencode($email), $url);
    $response = wp_safe_remote_get($url, ['timeout'=>8,'redirection'=>2,'limit_response_size'=>262144,'headers'=>['User-Agent'=>'UA-Web-Finder-Mail-Autoconfig/' . CMSF_VERSION . '']]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return [];
    return cmsf_smtp_parse_autoconfig(wp_remote_retrieve_body($response), $email);
}

function cmsf_smtp_ispdb($domain, $email) {
    $domain = strtolower(trim((string)$domain));
    if (!$domain || !preg_match('/^[a-z0-9.-]+$/', $domain)) return [];
    return cmsf_smtp_fetch_autoconfig('https://autoconfig.thunderbird.net/v1.1/'.rawurlencode($domain), $email);
}

/**
 * Test SMTP connectivity and authentication without sending an email.
 * A real test message is sent only once, after a candidate passes this probe.
 */
function cmsf_smtp_probe($candidate, $password) {
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        $phpmailer_dir = ABSPATH . WPINC . '/PHPMailer/';
        foreach (['Exception.php','PHPMailer.php','SMTP.php'] as $phpmailer_file) {
            $full_path = $phpmailer_dir . $phpmailer_file;
            if (is_readable($full_path)) require_once $full_path;
        }
    }
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        return ['ok'=>false,'error'=>'Бібліотека PHPMailer недоступна для перевірки SMTP.'];
    }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string)$candidate['host'];
    $mail->Port = (int)$candidate['port'];
    $mail->SMTPAuth = true;
    $mail->Username = (string)($candidate['username'] ?? '');
    $mail->Password = (string)$password;
    $mail->SMTPSecure = $candidate['encryption'] === 'none' ? '' : (string)$candidate['encryption'];
    $mail->SMTPAutoTLS = ($candidate['encryption'] === 'tls');
    $mail->SMTPDebug = 0;
    $mail->Timeout = 8;
    $mail->SMTPKeepAlive = false;
    try {
        $ok = $mail->smtpConnect();
        $mail->smtpClose();
        return $ok ? ['ok'=>true,'error'=>''] : ['ok'=>false,'error'=>'SMTP-сервер відхилив підключення або авторизацію.'];
    } catch (\Throwable $e) {
        $mail->smtpClose();
        return ['ok'=>false,'error'=>sanitize_text_field($e->getMessage())];
    }
}

function cmsf_smtp_discover_candidates($email, $legacy_host = '') {
    $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
    if (!$domain || !preg_match('/^[a-z0-9.-]+$/', $domain)) return [];
    $out = [];
    $add = function($items) use (&$out) {
        foreach ((array)$items as $item) {
            $host = strtolower(rtrim(trim((string)($item['host'] ?? '')), '.'));
            $port = (int)($item['port'] ?? 0);
            $enc = (string)($item['encryption'] ?? '');
            if (!$host || !preg_match('/^[a-z0-9.-]+$/', $host) || strpos($host, '..') !== false || $port < 1 || $port > 65535 || !in_array($enc, ['ssl','tls','none'], true)) continue;
            $item['host']=$host; $item['port']=$port; $item['encryption']=$enc;
            $item['username']=sanitize_text_field((string)($item['username'] ?? $email)) ?: $email;
            $out[$host.'|'.$port.'|'.$enc.'|'.$item['username']]=$item;
        }
    };

    // Provider's own official configuration endpoints.
    $add(cmsf_smtp_fetch_autoconfig('https://autoconfig.'.$domain.'/mail/config-v1.1.xml', $email));
    $add(cmsf_smtp_fetch_autoconfig('https://'.$domain.'/.well-known/autoconfig/mail/config-v1.1.xml', $email));

    // Mozilla's public ISP database.
    $add(cmsf_smtp_ispdb($domain, $email));

    // MX identifies the actual mail infrastructure, which may differ from the website host.
    $mx=[]; $weights=[];
    if (function_exists('getmxrr') && @getmxrr($domain,$mx,$weights) && $mx) {
        array_multisort($weights,SORT_ASC,$mx);
        foreach (array_slice($mx,0,3) as $mxhost) {
            $mxhost=rtrim(strtolower((string)$mxhost),'.');
            $labels=explode('.',$mxhost);
            if (count($labels)>=2) {
                // Try the exact MX hostname first; last-two-label extraction is not public-suffix aware.
                $add(cmsf_smtp_ispdb($mxhost,$email));
                $base=implode('.',array_slice($labels,-2));
                if ($base!==$domain && $base!==$mxhost) $add(cmsf_smtp_ispdb($base,$email));
            }
        }
    }

    // Last-resort guesses. MX hosts are not assumed to be SMTP unless verified by the test.
    foreach (['mail.'.$domain,'smtp.'.$domain,'submission.'.$domain] as $host) {
        $add([
            ['host'=>$host,'port'=>465,'encryption'=>'ssl','username'=>$email],
            ['host'=>$host,'port'=>587,'encryption'=>'tls','username'=>$email],
        ]);
    }
    if ($legacy_host) $add([
        ['host'=>$legacy_host,'port'=>465,'encryption'=>'ssl','username'=>$email],
        ['host'=>$legacy_host,'port'=>587,'encryption'=>'tls','username'=>$email],
    ]);
    return array_values($out);
}

add_action('phpmailer_init', function($phpmailer) {
    $s=cmsf_smtp_settings();
    if (empty($s['enabled']) || empty($s['host']) || empty($s['username']) || empty($s['password'])) return;
    $phpmailer->isSMTP();
    $phpmailer->Host=sanitize_text_field($s['host']);
    $phpmailer->SMTPAuth=true;
    $phpmailer->Port=(int)$s['port'];
    $phpmailer->Username=sanitize_text_field($s['username']);
    $phpmailer->Password=(string)$s['password'];
    $phpmailer->SMTPSecure=$s['encryption']==='none'?'':$s['encryption'];
    $phpmailer->SMTPAutoTLS=($s['encryption']==='tls');
    $phpmailer->Timeout=15;
    $phpmailer->SMTPDebug=0;
    $phpmailer->setFrom(sanitize_email($s['username']),get_bloginfo('name'),false);
    $phpmailer->Sender=sanitize_email($s['username']);
},9999);

add_filter('wp_mail_from',function($from){
    $s=cmsf_smtp_settings();
    if(!empty($s['enabled'])&&!empty($s['password'])&&is_email($s['username']??'')) return sanitize_email($s['username']);
    if(stripos((string)$from,'wordpress@')===0) return sanitize_email(get_option('admin_email'))?:$from;
    return $from;
},20);
add_filter('wp_mail_from_name',function($name){
    if(function_exists('cmsf_settings')){$wf=cmsf_settings();if(!empty($wf['from_name']))return (string)$wf['from_name'];}
    return $name;
},20);

/** Detect SMTP from the email address, send a real test email, and save only a successful profile. */
add_action('wp_ajax_cmsf_smtp_autoconnect',function(){
    if(!current_user_can('manage_options')) wp_send_json_error('Недостатньо прав.');
    check_ajax_referer('cmsf','nonce');
    $email=sanitize_email(wp_unslash($_POST['email']??''));
    $password=(string)wp_unslash($_POST['password']??'');
    $test_to=sanitize_email(wp_unslash($_POST['test_to']??''));
    if(!is_email($email)) wp_send_json_error('Введіть правильну електронну адресу.');
    if(!$test_to) $test_to=$email;
    if(!is_email($test_to)) wp_send_json_error('Перевірте адресу для тестового листа.');
    $old=cmsf_smtp_settings();
    if($password==='' && strtolower((string)$old['username'])===strtolower($email)) $password=(string)$old['password'];
    if($password==='') wp_send_json_error('Введіть пароль поштової скриньки або пароль застосунку, якщо його вимагає сервіс.');

    $candidates=cmsf_smtp_discover_candidates($email,!empty($old['host'])?$old['host']:'');
    if(!$candidates) wp_send_json_error('Не вдалося автоматично знайти налаштування пошти для цього домену.');
    $diagnostics=[];
    $connected_candidate=null;
    foreach($candidates as $candidate){
        $probe=cmsf_smtp_probe($candidate,$password);
        if(!empty($probe['ok'])){
            $connected_candidate=$candidate;
            break;
        }
        $security=strtoupper($candidate['encryption']);
        $diagnostics[]=$candidate['host'].':'.$candidate['port'].' ('.$security.') — '.($probe['error']?:'підключення не вдалося');
    }

    if($connected_candidate){
        $trial=['enabled'=>1,'provider'=>'Автоматично визначено','host'=>$connected_candidate['host'],'port'=>$connected_candidate['port'],'encryption'=>$connected_candidate['encryption'],'username'=>$connected_candidate['username']??$email,'password'=>$password];
        update_option('cmsf_smtp_settings',$trial,false);
        $GLOBALS['cmsf_smtp_autoconnect_error']='';
        $capture=function($error){if(is_wp_error($error))$GLOBALS['cmsf_smtp_autoconnect_error']=$error->get_error_message();};
        add_action('wp_mail_failed',$capture);
        $sent=wp_mail($test_to,'UA Web Finder — перевірка пошти',"Це тестовий лист UA Web Finder.\\n\\nПоштове підключення перевірено.\\n\\n".home_url(),['Content-Type: text/plain; charset=UTF-8']);
        remove_action('wp_mail_failed',$capture);
        if($sent){
            update_option('cmsf_smtp_settings',$trial,false);
            wp_send_json_success(['message'=>'SMTP підключено. Один тестовий лист передано на '.$test_to.'. Перевірте вхідні та папку «Спам».','email'=>$email,'host'=>$connected_candidate['host'],'port'=>$connected_candidate['port'],'encryption'=>strtoupper($connected_candidate['encryption'])]);
        }
        update_option('cmsf_smtp_settings',$old,false);
        $send_error=(string)$GLOBALS['cmsf_smtp_autoconnect_error'];
        wp_send_json_error('SMTP-сервер прийняв підключення, але не вдалося надіслати тестовий лист.'.($send_error!==''?' Деталі: '.wp_strip_all_tags($send_error):' Перевірте адресу отримувача та права відправлення.'));
    }

    update_option('cmsf_smtp_settings',$old,false);
    $message='Не вдалося підключитися до жодного знайденого SMTP-сервера. Це помилка мережевого підключення або параметрів сервера; пароль не обов’язково неправильний.';
    if($diagnostics) $message.=' Перевірені варіанти: '.implode('; ',array_slice($diagnostics,0,8));
    if(count($diagnostics)>8) $message.='; та ще '.(count($diagnostics)-8).' варіант(и).';
    wp_send_json_error($message);
});

/** Backward-compatible actions for installations upgraded from older builds. */
add_action('wp_ajax_cmsf_smtp_save',function(){
    if(!current_user_can('manage_options'))wp_send_json_error('Недостатньо прав.');
    check_ajax_referer('cmsf','nonce');
    $old=cmsf_smtp_settings();$host=sanitize_text_field(wp_unslash($_POST['host']??''));$email=sanitize_email(wp_unslash($_POST['username']??''));
    $password=(string)wp_unslash($_POST['password']??'');$port=absint($_POST['port']??465);$enc=sanitize_text_field(wp_unslash($_POST['encryption']??'ssl'));
    if(!$host||!is_email($email)||$port<1||$port>65535||!in_array($enc,['ssl','tls','none'],true))wp_send_json_error('Перевірте параметри пошти.');
    if($password==='')$password=$old['password'];
    update_option('cmsf_smtp_settings',['enabled'=>!empty($_POST['enabled'])?1:0,'provider'=>sanitize_text_field(wp_unslash($_POST['provider']??'')),'host'=>$host,'port'=>$port,'encryption'=>$enc,'username'=>$email,'password'=>$password],false);
    wp_send_json_success('Налаштування пошти збережено.');
});
add_action('wp_ajax_cmsf_smtp_test',function(){
    if(!current_user_can('manage_options'))wp_send_json_error('Недостатньо прав.');
    check_ajax_referer('cmsf','nonce');$s=cmsf_smtp_settings();$to=sanitize_email(wp_unslash($_POST['to']??''));
    if(empty($s['enabled'])||empty($s['password']))wp_send_json_error('Спочатку підключіть пошту.');
    if(!is_email($to))wp_send_json_error('Вкажіть правильну адресу отримувача.');
    $GLOBALS['cmsf_smtp_test_error']='';$capture=function($error){if(is_wp_error($error))$GLOBALS['cmsf_smtp_test_error']=$error->get_error_message();};
    add_action('wp_mail_failed',$capture);$ok=wp_mail($to,'UA Web Finder — тест пошти',"Тестовий лист UA Web Finder.\n\n".home_url(),['Content-Type: text/plain; charset=UTF-8']);remove_action('wp_mail_failed',$capture);
    if($ok)wp_send_json_success('Тестовий лист передано. Перевірте вхідні та папку «Спам».');
    wp_send_json_error($GLOBALS['cmsf_smtp_test_error']?:'Не вдалося надіслати тестовий лист.');
});

/** Friendly setup screen; technical connection values are displayed read-only. */
add_action('admin_footer',function(){
    if(!current_user_can('manage_options')||(($_GET['page']??'')!=='cmsf-settings'))return;
    $s=cmsf_smtp_settings();$nonce=wp_create_nonce('cmsf');
    $connected=!empty($s['enabled'])&&!empty($s['password'])&&!empty($s['host']);
    ?>
    <style>
    #cmsf-smtp-box{margin-top:20px;padding:20px;background:#fff;border:1px solid #dcdcde;border-radius:6px}
    #cmsf-smtp-box h2{margin-top:0}#cmsf-smtp-box .cmsf-smtp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
    #cmsf-smtp-box label{display:block;font-weight:600}#cmsf-smtp-box input{display:block;width:100%;max-width:100%;margin-top:6px}
    #cmsf-smtp-message{display:block;margin-top:12px;font-weight:600}#cmsf-smtp-details{margin-top:16px;padding:12px;background:#f6f7f7;border-radius:5px}
    @media(max-width:700px){#cmsf-smtp-box .cmsf-smtp-grid{grid-template-columns:1fr}}
    </style>
    <script>
    document.addEventListener('DOMContentLoaded',function(){
        const card=document.querySelector('.wrap.cmsf[data-page="settings"] .cmsf-card');
        if(!card||document.getElementById('cmsf-smtp-box'))return;
        const box=document.createElement('section');box.id='cmsf-smtp-box';
        box.innerHTML = `
            <h2>Підключення пошти для розсилок</h2>
            <p>Введіть адресу та пароль поштової скриньки. UA Web Finder сам знайде поштовий сервіс і підбере параметри. Технічні налаштування змінювати не потрібно.</p>
            <div class="cmsf-smtp-grid">
                <label>Ваша електронна адреса<input type="email" id="cmsf-smtp-email" value="<?php echo esc_attr($s['username']); ?>" placeholder="name@example.com" autocomplete="username"></label>
                <label>Пароль поштової скриньки<input type="password" id="cmsf-smtp-password" autocomplete="new-password" placeholder="<?php echo $connected ? 'Пароль збережено — залиште порожнім' : 'Введіть пароль або пароль застосунку'; ?>"></label>
                <label>Куди надіслати тестовий лист<input type="email" id="cmsf-smtp-test-to" value="<?php echo esc_attr($s['username'] ?: get_option('admin_email')); ?>" placeholder="Email для перевірки"></label>
            </div>
            <p style="margin-top:16px"><button type="button" class="button button-primary" id="cmsf-smtp-connect">Перевірити та підключити</button><span id="cmsf-smtp-message" role="status"></span></p>
            <div id="cmsf-smtp-details" <?php echo $connected ? '' : 'hidden'; ?>>
                <strong>Параметри підключення</strong>
                <div>Поштова адреса: <span id="cmsf-smtp-detail-email"><?php echo esc_html($s['username']); ?></span></div>
                <div>Сервер: <code id="cmsf-smtp-detail-host"><?php echo esc_html($s['host']); ?></code></div>
                <div>Порт: <code id="cmsf-smtp-detail-port"><?php echo (int)$s['port']; ?></code></div>
                <div>Захист: <code id="cmsf-smtp-detail-encryption"><?php echo esc_html(strtoupper($s['encryption'])); ?></code></div>
            </div>`;
        card.appendChild(box);
        const ajaxUrl=<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
        const nonce=<?php echo wp_json_encode($nonce); ?>;
        const button=document.getElementById('cmsf-smtp-connect');const message=document.getElementById('cmsf-smtp-message');
        button.addEventListener('click',async function(){
            button.disabled=true;message.style.color='#555';message.textContent='Визначаємо параметри та перевіряємо пошту...';
            const body=new URLSearchParams({action:'cmsf_smtp_autoconnect',nonce:nonce,email:document.getElementById('cmsf-smtp-email').value,password:document.getElementById('cmsf-smtp-password').value,test_to:document.getElementById('cmsf-smtp-test-to').value});
            try{
                const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()});
                const result=await response.json();
                if(!result.success){message.style.color='#b32d2e';message.textContent=result.data||'Не вдалося підключити пошту.';return;}
                const data=result.data;message.style.color='#008a20';message.textContent=data.message;
                document.getElementById('cmsf-smtp-password').value='';
                document.getElementById('cmsf-smtp-password').placeholder='Пароль збережено — залиште порожнім';
                document.getElementById('cmsf-smtp-details').hidden=false;
                
                document.getElementById('cmsf-smtp-detail-email').textContent=data.email;
                document.getElementById('cmsf-smtp-detail-host').textContent=data.host;
                document.getElementById('cmsf-smtp-detail-port').textContent=data.port;
                document.getElementById('cmsf-smtp-detail-encryption').textContent=data.encryption;
            }catch(error){message.style.color='#b32d2e';message.textContent='Не вдалося отримати відповідь від WordPress. Спробуйте ще раз.';}
            finally{button.disabled=false;}
        });
    });
    </script>
    <?php
});
