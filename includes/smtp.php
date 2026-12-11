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

/** Known providers first; unknown providers fall back to the user's own mail domain. */
function cmsf_smtp_profile_candidates($provider, $email, $legacy_host = '') {
    $p = strtolower(trim((string)$provider));
    $domain = strtolower(substr(strrchr((string)$email, '@') ?: '', 1));
    $out = [];
    $add = function($host, $port, $encryption) use (&$out) {
        $host = strtolower(trim((string)$host));
        if (!$host || preg_match('/[^a-z0-9.-]/', $host) || strpos($host, '..') !== false) return;
        $out[$host.'|'.$port.'|'.$encryption] = ['host'=>$host,'port'=>(int)$port,'encryption'=>$encryption];
    };
    $profiles = [
        'gmail'=>['smtp.gmail.com',465,'ssl','smtp.gmail.com',587,'tls'],
        'google'=>['smtp.gmail.com',465,'ssl','smtp.gmail.com',587,'tls'],
        'outlook'=>['smtp.office365.com',587,'tls','smtp-mail.outlook.com',587,'tls'],
        'office 365'=>['smtp.office365.com',587,'tls','smtp.office365.com',465,'ssl'],
        'microsoft 365'=>['smtp.office365.com',587,'tls','smtp.office365.com',465,'ssl'],
        'hotmail'=>['smtp-mail.outlook.com',587,'tls','smtp-mail.outlook.com',465,'ssl'],
        'live.com'=>['smtp-mail.outlook.com',587,'tls','smtp-mail.outlook.com',465,'ssl'],
        'ukr.net'=>['smtp.ukr.net',465,'ssl','smtp.ukr.net',587,'tls'],
        'yahoo'=>['smtp.mail.yahoo.com',465,'ssl','smtp.mail.yahoo.com',587,'tls'],
        'icloud'=>['smtp.mail.me.com',587,'tls','smtp.mail.me.com',465,'ssl'],
        'zoho'=>['smtp.zoho.com',465,'ssl','smtp.zoho.com',587,'tls'],
    ];
    foreach ($profiles as $needle=>$profile) {
        if (strpos($p,$needle)!==false || strpos($domain,$needle)!==false) {
            $add($profile[0],$profile[1],$profile[2]);
            $add($profile[3],$profile[4],$profile[5]);
            break;
        }
    }
    // A full SMTP hostname may be entered as the provider name.
    if (preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/i',$p)) {
        $add($p,465,'ssl'); $add($p,587,'tls');
    }
    // Generic hosting mailboxes: common server names for the email domain.
    if ($domain && strpos($domain,'.')!==false) {
        $add('mail.'.$domain,465,'ssl'); $add('mail.'.$domain,587,'tls');
        $add('smtp.'.$domain,465,'ssl'); $add('smtp.'.$domain,587,'tls');
        if (function_exists('getmxrr')) {
            $mx=[]; $weights=[];
            if (@getmxrr($domain,$mx,$weights) && $mx) {
                array_multisort($weights,SORT_ASC,$mx);
                foreach (array_slice($mx,0,2) as $mxhost) {
                    $mxhost=rtrim(strtolower((string)$mxhost),'.');
                    if ($mxhost!==$domain && strpos($mxhost,'.')!==false) {
                        $add($mxhost,465,'ssl'); $add($mxhost,587,'tls');
                    }
                }
            }
        }
    }
    // Preserve a previously configured custom server as a fallback.
    if ($legacy_host) { $add($legacy_host,465,'ssl'); $add($legacy_host,587,'tls'); }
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

/** Detect settings, send a real test email, and save only a successful profile. */
add_action('wp_ajax_cmsf_smtp_autoconnect',function(){
    if(!current_user_can('manage_options')) wp_send_json_error('Недостатньо прав.');
    check_ajax_referer('cmsf','nonce');
    $provider=sanitize_text_field(wp_unslash($_POST['provider']??''));
    $email=sanitize_email(wp_unslash($_POST['email']??''));
    $password=(string)wp_unslash($_POST['password']??'');
    $test_to=sanitize_email(wp_unslash($_POST['test_to']??''));
    if(!$provider) wp_send_json_error('Вкажіть назву провайдера пошти.');
    if(!is_email($email)) wp_send_json_error('Вкажіть правильну електронну адресу.');
    if(!$test_to) $test_to=$email;
    if(!is_email($test_to)) wp_send_json_error('Перевірте адресу для тестового листа.');
    $old=cmsf_smtp_settings();
    if($password==='' && strtolower((string)$old['username'])===strtolower($email)) $password=(string)$old['password'];
    if($password==='') wp_send_json_error('Введіть пароль поштової скриньки або пароль застосунку, якщо його вимагає сервіс.');
    $candidates=cmsf_smtp_profile_candidates($provider,$email,!empty($old['host'])?$old['host']:'');
    if(!$candidates) wp_send_json_error('Не вдалося визначити поштовий сервер. Перевірте назву провайдера.');
    $last_error='';
    foreach($candidates as $candidate){
        $trial=['enabled'=>1,'provider'=>$provider,'host'=>$candidate['host'],'port'=>$candidate['port'],'encryption'=>$candidate['encryption'],'username'=>$email,'password'=>$password];
        update_option('cmsf_smtp_settings',$trial,false);
        $GLOBALS['cmsf_smtp_autoconnect_error']='';
        $capture=function($error){if(is_wp_error($error))$GLOBALS['cmsf_smtp_autoconnect_error']=$error->get_error_message();};
        add_action('wp_mail_failed',$capture);
        $sent=wp_mail($test_to,'UA Web Finder — перевірка пошти',"Це тестовий лист UA Web Finder.\n\nПоштове підключення перевірено.\n\n".home_url(),['Content-Type: text/plain; charset=UTF-8']);
        remove_action('wp_mail_failed',$capture);
        if($sent){
            update_option('cmsf_smtp_settings',$trial,false);
            wp_send_json_success(['message'=>'Пошту підключено. Тестовий лист передано для '.$test_to.'. Перевірте вхідні та папку «Спам».','provider'=>$provider,'email'=>$email,'host'=>$candidate['host'],'port'=>$candidate['port'],'encryption'=>strtoupper($candidate['encryption'])]);
        }
        $last_error=(string)$GLOBALS['cmsf_smtp_autoconnect_error'];
    }
    update_option('cmsf_smtp_settings',$old,false);
    $message='Не вдалося автоматично підключити пошту. Перевірте назву провайдера, адресу та пароль.';
    if($last_error!=='') $message.=' Деталі: '.wp_strip_all_tags($last_error);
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
            <p>Вкажіть провайдера, адресу та пароль поштової скриньки. UA Web Finder сам підбере параметри сервера, перевірить підключення і надішле тестовий лист. Технічні параметри змінювати не потрібно.</p>
            <div class="cmsf-smtp-grid">
                <label>Провайдер пошти<input type="text" id="cmsf-smtp-provider" value="<?php echo esc_attr($s['provider']); ?>" placeholder="Назва хостингу або поштового сервісу"></label>
                <label>Ваша електронна адреса<input type="email" id="cmsf-smtp-email" value="<?php echo esc_attr($s['username']); ?>" placeholder="name@example.com" autocomplete="username"></label>
                <label>Пароль поштової скриньки<input type="password" id="cmsf-smtp-password" autocomplete="new-password" placeholder="<?php echo $connected ? 'Пароль збережено — залиште порожнім' : 'Введіть пароль або пароль застосунку'; ?>"></label>
                <label>Куди надіслати тестовий лист<input type="email" id="cmsf-smtp-test-to" value="<?php echo esc_attr($s['username'] ?: get_option('admin_email')); ?>" placeholder="Email для перевірки"></label>
            </div>
            <p style="margin-top:16px"><button type="button" class="button button-primary" id="cmsf-smtp-connect">Перевірити та підключити</button><span id="cmsf-smtp-message" role="status"></span></p>
            <div id="cmsf-smtp-details" <?php echo $connected ? '' : 'hidden'; ?>>
                <strong>Параметри підключення</strong>
                <div>Провайдер: <span id="cmsf-smtp-detail-provider"><?php echo esc_html($s['provider']); ?></span></div>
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
            const body=new URLSearchParams({action:'cmsf_smtp_autoconnect',nonce:nonce,provider:document.getElementById('cmsf-smtp-provider').value,email:document.getElementById('cmsf-smtp-email').value,password:document.getElementById('cmsf-smtp-password').value,test_to:document.getElementById('cmsf-smtp-test-to').value});
            try{
                const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()});
                const result=await response.json();
                if(!result.success){message.style.color='#b32d2e';message.textContent=result.data||'Не вдалося підключити пошту.';return;}
                const data=result.data;message.style.color='#008a20';message.textContent=data.message;
                document.getElementById('cmsf-smtp-password').value='';
                document.getElementById('cmsf-smtp-password').placeholder='Пароль збережено — залиште порожнім';
                document.getElementById('cmsf-smtp-details').hidden=false;
                document.getElementById('cmsf-smtp-detail-provider').textContent=data.provider;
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
