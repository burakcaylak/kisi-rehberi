<?php
/**
 * Plugin Name: Kişi Rehberi
 * Description: WordPress siteniz için kişi/dahili numaralar rehberi.
 * Version: 1.5.0
 * Author: Ahmet Burak ÇAYLAK
 * Text Domain: kisi-rehberi
 */

if (!defined('ABSPATH')) exit;

define('KISI_REHBERI_VERSION', '1.8.6');
define('KISI_REHBERI_PATH', plugin_dir_path(__FILE__));
define('KISI_REHBERI_URL', plugin_dir_url(__FILE__));

// PhpSpreadsheet
$autoload = WP_PLUGIN_DIR . '/ofis-rehberi/vendor/autoload.php';
if (file_exists($autoload)) require_once $autoload;

// Aktivasyon
register_activation_hook(__FILE__, 'kisi_rehberi_activate');
function kisi_rehberi_activate() { 
    kisi_rehberi_create_tables(); 
    delete_transient('kisi_rehberi_users');
    delete_transient('kisi_rehberi_frontend');
}

// Her yüklemede cache kontrolü (versiyon değişikliği)
add_action('admin_init', function() {
    $v = get_option('kisi_rehberi_db_version', '0');
    if ($v !== KISI_REHBERI_VERSION) {
        kisi_rehberi_create_tables();
        delete_transient('kisi_rehberi_users');
        delete_transient('kisi_rehberi_frontend');
        update_option('kisi_rehberi_db_version', KISI_REHBERI_VERSION);
    }
});

// Frontend'de de cache kontrolü
add_action('init', function() {
    $v = get_option('kisi_rehberi_db_version', '0');
    if ($v !== KISI_REHBERI_VERSION) {
        delete_transient('kisi_rehberi_users');
        delete_transient('kisi_rehberi_frontend');
        update_option('kisi_rehberi_db_version', KISI_REHBERI_VERSION);
    }
});

function kisi_rehberi_create_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}kisi_rehberi_ozel (id bigint(20) AUTO_INCREMENT, display_name varchar(255), user_email varchar(255), dahili varchar(50), departman varchar(255), bolum varchar(255), unvan varchar(255), gorev varchar(255), lokasyon varchar(255), PRIMARY KEY (id)) $charset");
    dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}kisi_rehberi_gizli (id bigint(20) AUTO_INCREMENT, user_id bigint(20), PRIMARY KEY (id), UNIQUE KEY user_id (user_id)) $charset");
    dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}kisi_rehberi_favoriler (id bigint(20) AUTO_INCREMENT, user_id bigint(20), favori_id varchar(50), created_at datetime DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY user_favori (user_id, favori_id)) $charset");
    // Lokasyon sütunu ekle (mevcut tablolar için)
    $wpdb->query("ALTER TABLE {$wpdb->prefix}kisi_rehberi_ozel ADD COLUMN lokasyon varchar(255) DEFAULT NULL");
    return true;
}

// Admin Menü
add_action('admin_menu', function() {
    add_menu_page('Kişi Rehberi', 'Kişi Rehberi', 'manage_options', 'kisi-rehberi', 'kisi_rehberi_admin_page', 'dashicons-phone', 2);
    add_submenu_page('kisi-rehberi', 'Kişi Listesi', 'Kişi Listesi', 'manage_options', 'kisi-rehberi', 'kisi_rehberi_admin_page');
    add_submenu_page('kisi-rehberi', 'Ayarlar', 'Ayarlar', 'manage_options', 'kisi-rehberi-ayarlar', 'kisi_rehberi_ayarlar_page');
});

// Menü Sırası
add_filter('custom_menu_order', '__return_true', 999);
add_filter('menu_order', function($m) {
    if (!is_array($m) || !in_array('kisi-rehberi', $m)) return $m;
    $m = array_values(array_diff($m, ['kisi-rehberi']));
    $i = array_search('index.php', $m);
    array_splice($m, $i !== false ? $i + 2 : 0, 0, ['kisi-rehberi']);
    return $m;
}, 999);

// Gizli kullanıcılar
function kisi_rehberi_get_hidden_users() {
    static $hidden = null;
    if ($hidden === null) {
        global $wpdb;
        $hidden = $wpdb->get_col("SELECT user_id FROM {$wpdb->prefix}kisi_rehberi_gizli");
    }
    return $hidden ?: [];
}

function kisi_rehberi_is_hidden($user_id) {
    return in_array($user_id, kisi_rehberi_get_hidden_users());
}

function kisi_rehberi_set_hidden($user_id, $hide) {
    global $wpdb;
    $table = $wpdb->prefix . 'kisi_rehberi_gizli';
    if ($hide) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (user_id) VALUES (%d)", $user_id));
    else $wpdb->delete($table, ['user_id' => $user_id]);
    kisi_rehberi_clear_cache();
}

function kisi_rehberi_clear_cache() {
    delete_transient('kisi_rehberi_users');
    delete_transient('kisi_rehberi_frontend');
}

// E-posta adresini kısalt (@ sonrası iki harf + ..) ve küçük harfe çevir
function kisi_rehberi_shorten_email($email) {
    if (empty($email) || strpos($email, '@') === false) {
        return $email;
    }
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return $email;
    }
    $local = mb_strtolower($parts[0], 'UTF-8');
    $domain = $parts[1];
    // @ sonrası ilk iki harfi al ve küçük harfe çevir
    $short_domain = mb_strtolower(mb_substr($domain, 0, 2, 'UTF-8'), 'UTF-8') . '..';
    return $local . '@' . $short_domain;
}

// Favoriler
function kisi_rehberi_get_user_favorites($user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return [];
    
    global $wpdb;
    return $wpdb->get_col($wpdb->prepare(
        "SELECT favori_id FROM {$wpdb->prefix}kisi_rehberi_favoriler WHERE user_id = %d ORDER BY created_at DESC",
        $user_id
    ));
}

function kisi_rehberi_is_favorite($favori_id, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    return in_array($favori_id, kisi_rehberi_get_user_favorites($user_id));
}

function kisi_rehberi_toggle_favorite($favori_id, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    
    global $wpdb;
    $table = $wpdb->prefix . 'kisi_rehberi_favoriler';
    
    if (kisi_rehberi_is_favorite($favori_id, $user_id)) {
        $wpdb->delete($table, ['user_id' => $user_id, 'favori_id' => $favori_id]);
        return false; // Favoriden çıkarıldı
    } else {
        $wpdb->insert($table, ['user_id' => $user_id, 'favori_id' => $favori_id]);
        return true; // Favoriye eklendi
    }
}

// Favori AJAX
add_action('wp_ajax_kisi_rehberi_toggle_favori', function() {
    if (!is_user_logged_in()) wp_send_json_error('Giriş yapmalısınız');
    
    $favori_id = sanitize_text_field($_POST['favori_id'] ?? '');
    if (!$favori_id) wp_send_json_error('Geçersiz ID');
    
    $is_fav = kisi_rehberi_toggle_favorite($favori_id);
    wp_send_json_success(['is_favorite' => $is_fav, 'message' => $is_fav ? 'Favorilere eklendi' : 'Favorilerden çıkarıldı']);
});

// Kullanıcı görselini al - Basit ve güvenilir
function kisi_rehberi_get_avatar($user_id) {
    // WordPress'in standart avatar sistemini kullan
    return get_avatar_url($user_id, ['size' => 80]);
}

// Özel kişiler
function kisi_rehberi_get_custom_persons() {
    static $custom = null;
    if ($custom !== null) return $custom;
    
    global $wpdb;
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}kisi_rehberi_ozel ORDER BY display_name");
    $ayarlar = get_option('kisi_rehberi_ayarlar', []);
    $default_avatar = !empty($ayarlar['default_avatar']) ? $ayarlar['default_avatar'] : get_avatar_url(0, ['size' => 50]);
    
    $custom = [];
    foreach ($rows as $r) {
        $custom[] = [
            'id' => 'ozel_' . $r->id, 'ozel_id' => $r->id,
            'display_name' => $r->display_name, 'user_email' => $r->user_email,
            'dahili' => $r->dahili, 'departman' => $r->departman, 'bolum' => $r->bolum,
            'gorev' => $r->gorev, 'unvan' => $r->unvan, 'lokasyon' => $r->lokasyon ?? '',
            'avatar_url' => $default_avatar,
            'profile_url' => '#', 'is_custom' => true, 'is_hidden' => false,
        ];
    }
    return $custom;
}

// Kullanıcı verisi
function kisi_rehberi_get_user_data($user_id) {
    $user = get_userdata($user_id);
    if (!$user) return null;
    
    $meta = get_user_meta($user_id);
    
    $data = [
        'id' => $user_id,
        'display_name' => $user->display_name,
        'user_email' => $user->user_email,
        'avatar_url' => kisi_rehberi_get_avatar($user_id),
        'profile_url' => function_exists('bp_members_get_user_url') ? bp_members_get_user_url($user_id) : (function_exists('bp_core_get_user_domain') ? bp_core_get_user_domain($user_id) : get_author_posts_url($user_id)),
        'dahili' => '', 'departman' => '', 'bolum' => '', 'gorev' => '', 'unvan' => '', 'lokasyon' => '',
        'is_custom' => false,
        'is_hidden' => kisi_rehberi_is_hidden($user_id),
    ];
    
    // Meta mapping
    $map = [
        'dahili' => ['dahili', 'extension', 'telephoneNumber', 'ipPhone'],
        'departman' => ['departman', 'department', 'mo_ldap_user_department'],
        'bolum' => ['bolum', 'division', 'ou', 'mo_ldap_user_division'],
        'unvan' => ['unvan', 'title', 'jobtitle', 'mo_ldap_user_title'],
        'gorev' => ['gorev', 'job_title', 'mo_ldap_user_jobtitle'],
        'lokasyon' => ['lokasyon', 'location', 'physicalDeliveryOfficeName', 'l', 'mo_ldap_user_location'],
    ];
    
    foreach ($map as $field => $keys) {
        foreach ($keys as $k) {
            if (!empty($meta[$k][0])) { $data[$field] = $meta[$k][0]; break; }
        }
    }
    
    // BuddyPress fallback (gorev ve unvan yer değiştirmiş: gorev→Unvan field_id=8, unvan→Görevi field_id=7)
    if (function_exists('xprofile_get_field_data')) {
        $bp = ['dahili' => 'Dahili', 'departman' => 'Departman', 'bolum' => 'Bölüm', 'lokasyon' => 'Lokasyon'];
        foreach ($bp as $f => $n) {
            if (empty($data[$f])) { $v = xprofile_get_field_data($n, $user_id); if ($v) $data[$f] = $v; }
        }
        // Görev ve Unvan yer değiştirmiş
        if (empty($data['gorev'])) { $v = xprofile_get_field_data('Unvan', $user_id); if ($v) $data['gorev'] = $v; }
        if (empty($data['unvan'])) { $v = xprofile_get_field_data('Görevi', $user_id); if ($v) $data['unvan'] = $v; }
    }
    
    return $data;
}

// Dahili kaydet
function kisi_rehberi_save_dahili($user_id, $dahili) {
    update_user_meta($user_id, 'dahili', $dahili);
    if (function_exists('xprofile_set_field_data')) {
        $field = xprofile_get_field_id_from_name('Dahili');
        if ($field) xprofile_set_field_data($field, $user_id, $dahili);
    }
}

// Alanı tüm kullanıcılara işle
function kisi_rehberi_sync_field_to_profiles($field_key) {
    $users = kisi_rehberi_get_all_users(false);
    $count = 0;
    
    // BuddyPress alan adları ve field_id'leri (gorev ve unvan yer değiştirmiş: gorev→Unvan field_id=8, unvan→Görevi field_id=7)
    $bp_fields = [
        'dahili' => ['name' => 'Dahili', 'id' => null],
        'lokasyon' => ['name' => 'Lokasyon', 'id' => null],
        'departman' => ['name' => 'Departman', 'id' => null],
        'bolum' => ['name' => 'Bölüm', 'id' => null],
        'gorev' => ['name' => 'Unvan', 'id' => 8],
        'unvan' => ['name' => 'Görevi', 'id' => 7],
    ];
    
    foreach ($users as $u) {
        // Özel kişileri atla
        if (!empty($u['is_custom'])) continue;
        
        $user_id = $u['id'];
        $value = $u[$field_key] ?? '';
        
        if (empty($value)) continue;
        
        // User meta kaydet
        update_user_meta($user_id, $field_key, $value);
        
        // BuddyPress xprofile kaydet
        if (function_exists('xprofile_set_field_data') && isset($bp_fields[$field_key])) {
            $field_info = $bp_fields[$field_key];
            $field_id = null;
            
            // Önce field_id kullan, yoksa alan adından bul
            if (!empty($field_info['id'])) {
                $field_id = $field_info['id'];
            } else {
                $field_id = xprofile_get_field_id_from_name($field_info['name']);
            }
            
            if ($field_id) {
                xprofile_set_field_data($field_id, $user_id, $value);
            }
        }
        
        $count++;
    }
    
    kisi_rehberi_clear_cache();
    return $count;
}

// Tüm kullanıcılar - Cached ve Optimize Edilmiş
function kisi_rehberi_get_all_users($for_frontend = false) {
    $cache_key = $for_frontend ? 'kisi_rehberi_frontend' : 'kisi_rehberi_users';
    $cached = get_transient($cache_key);
    if ($cached !== false) return $cached;
    
    $ayarlar = get_option('kisi_rehberi_ayarlar', []);
    $roller = $ayarlar['roller'] ?? [];
    $sadece_dahili = $for_frontend && !empty($ayarlar['sadece_dahili_olanlar']);
    $hidden = kisi_rehberi_get_hidden_users();
    
    // WordPress'in get_users() fonksiyonunu kullan ama meta sorgularını optimize et
    $args = ['number' => -1, 'orderby' => 'display_name', 'order' => 'ASC'];
    if ($roller) $args['role__in'] = $roller;
    
    $users = get_users($args);
    
    if (empty($users)) {
        $user_ids = [];
    } else {
        $user_ids = array_map(function($u) { return $u->ID; }, $users);
    }
    
    global $wpdb;
    
    // Tüm kullanıcıların meta verilerini toplu olarak çek (N+1 sorgu problemini çöz)
    $meta_keys = ['dahili', 'extension', 'telephoneNumber', 'ipPhone', 'departman', 'department', 'mo_ldap_user_department', 
                  'bolum', 'division', 'ou', 'mo_ldap_user_division', 'unvan', 'title', 'jobtitle', 'mo_ldap_user_title',
                  'gorev', 'job_title', 'mo_ldap_user_jobtitle', 'lokasyon', 'location', 'physicalDeliveryOfficeName', 'l', 'mo_ldap_user_location'];
    
    $all_meta = [];
    if (!empty($user_ids)) {
        // User ID'leri int'e çevir ve güvenli hale getir
        $user_ids_int = array_map('intval', $user_ids);
        $user_ids_placeholders = implode(',', array_fill(0, count($user_ids_int), '%d'));
        
        // Meta key'leri güvenli hale getir
        $meta_keys_placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
        
        // Prepare ile güvenli sorgu
        $meta_query = $wpdb->prepare(
            "SELECT user_id, meta_key, meta_value 
             FROM {$wpdb->usermeta} 
             WHERE user_id IN ($user_ids_placeholders) 
             AND meta_key IN ($meta_keys_placeholders)",
            array_merge($user_ids_int, $meta_keys)
        );
        
        $meta_results = $wpdb->get_results($meta_query);
        
        // Meta verilerini user_id bazında grupla
        foreach ($meta_results as $meta) {
            if (!isset($all_meta[$meta->user_id])) {
                $all_meta[$meta->user_id] = [];
            }
            $all_meta[$meta->user_id][$meta->meta_key] = $meta->meta_value;
        }
    }
    
    $result = [];
    $seen_emails = [];
    
    foreach ($users as $u) {
        if ($for_frontend && in_array($u->ID, $hidden)) continue;
        
        $meta = $all_meta[$u->ID] ?? [];
        
        // Optimize edilmiş kullanıcı verisi oluştur
        $d = [
            'id' => $u->ID,
            'display_name' => $u->display_name,
            'user_email' => $u->user_email,
            'avatar_url' => kisi_rehberi_get_avatar($u->ID),
            'profile_url' => function_exists('bp_members_get_user_url') ? bp_members_get_user_url($u->ID) : (function_exists('bp_core_get_user_domain') ? bp_core_get_user_domain($u->ID) : get_author_posts_url($u->ID)),
            'dahili' => '', 'departman' => '', 'bolum' => '', 'gorev' => '', 'unvan' => '', 'lokasyon' => '',
            'is_custom' => false,
            'is_hidden' => in_array($u->ID, $hidden),
        ];
        
        // Meta mapping - önceden çekilmiş meta verilerini kullan
        $map = [
            'dahili' => ['dahili', 'extension', 'telephoneNumber', 'ipPhone'],
            'departman' => ['departman', 'department', 'mo_ldap_user_department'],
            'bolum' => ['bolum', 'division', 'ou', 'mo_ldap_user_division'],
            'unvan' => ['unvan', 'title', 'jobtitle', 'mo_ldap_user_title'],
            'gorev' => ['gorev', 'job_title', 'mo_ldap_user_jobtitle'],
            'lokasyon' => ['lokasyon', 'location', 'physicalDeliveryOfficeName', 'l', 'mo_ldap_user_location'],
        ];
        
        foreach ($map as $field => $keys) {
            foreach ($keys as $k) {
                if (!empty($meta[$k])) { 
                    $d[$field] = $meta[$k]; 
                    break; 
                }
            }
        }
        
        // BuddyPress fallback (sadece gerekirse - lazy load)
        if (function_exists('xprofile_get_field_data')) {
            $bp = ['dahili' => 'Dahili', 'departman' => 'Departman', 'bolum' => 'Bölüm', 'lokasyon' => 'Lokasyon'];
            foreach ($bp as $f => $n) {
                if (empty($d[$f])) { 
                    $v = xprofile_get_field_data($n, $u->ID); 
                    if ($v) $d[$f] = $v; 
                }
            }
            if (empty($d['gorev'])) { 
                $v = xprofile_get_field_data('Unvan', $u->ID); 
                if ($v) $d['gorev'] = $v; 
            }
            if (empty($d['unvan'])) { 
                $v = xprofile_get_field_data('Görevi', $u->ID); 
                if ($v) $d['unvan'] = $v; 
            }
        }
        
        // Aynı e-posta bir kez listelensin
        $email_key = $d['user_email'] ? mb_strtolower(trim($d['user_email']), 'UTF-8') : null;
        if ($email_key && isset($seen_emails[$email_key])) continue;
        if ($sadece_dahili && empty($d['dahili'])) continue;
        $result[] = $d;
        if ($email_key) $seen_emails[$email_key] = true;
    }
    
    // Özel kişiler
    foreach (kisi_rehberi_get_custom_persons() as $c) {
        $email_key = $c['user_email'] ? mb_strtolower(trim($c['user_email']), 'UTF-8') : null;
        if ($email_key && isset($seen_emails[$email_key])) continue;
        if ($sadece_dahili && empty($c['dahili'])) continue;
        $result[] = $c;
        if ($email_key) $seen_emails[$email_key] = true;
    }
    
    usort($result, function($a, $b) { return strcasecmp($a['display_name'], $b['display_name']); });
    
    // Transient süresini 1 saate çıkar (3600 saniye = 60 dakika)
    // Bu sayede her sayfa yüklemesinde sorgu yapılmaz
    set_transient($cache_key, $result, 3600);
    return $result;
}

// Admin Sayfası
function kisi_rehberi_admin_page() {
    global $wpdb;
    
    // Gizle/Göster
    if (isset($_GET['action'], $_GET['user_id'], $_GET['_wpnonce']) && $_GET['action'] === 'toggle_hidden' && wp_verify_nonce($_GET['_wpnonce'], 'kisi_toggle_hidden')) {
        $uid = intval($_GET['user_id']);
        kisi_rehberi_set_hidden($uid, !kisi_rehberi_is_hidden($uid));
        wp_redirect(admin_url('admin.php?page=kisi-rehberi&msg=' . (kisi_rehberi_is_hidden($uid) ? 'hidden' : 'shown')));
        exit;
    }
    
    if (isset($_GET['msg'])) {
        echo $_GET['msg'] === 'hidden' ? '<div class="notice notice-warning is-dismissible"><p>✅ Kullanıcı gizlendi!</p></div>' : '<div class="notice notice-success is-dismissible"><p>✅ Kullanıcı gösterildi!</p></div>';
    }
    
    // Güncelleme
    if (isset($_POST['kisi_rehberi_kisi_guncelle'], $_POST['edit_user_id'])) {
        check_admin_referer('kisi_rehberi_kisi_guncelle');
        $uid = $_POST['edit_user_id'];
        
        if (strpos($uid, 'ozel_') === 0) {
            $wpdb->update($wpdb->prefix . 'kisi_rehberi_ozel', [
                'display_name' => sanitize_text_field($_POST['display_name'] ?? ''),
                'user_email' => sanitize_email($_POST['user_email'] ?? ''),
                'dahili' => sanitize_text_field($_POST['dahili'] ?? ''),
                'lokasyon' => sanitize_text_field($_POST['lokasyon'] ?? ''),
                'departman' => sanitize_text_field($_POST['departman'] ?? ''),
                'bolum' => sanitize_text_field($_POST['bolum'] ?? ''),
                'unvan' => sanitize_text_field($_POST['unvan'] ?? ''),
                'gorev' => sanitize_text_field($_POST['gorev'] ?? ''),
            ], ['id' => intval(str_replace('ozel_', '', $uid))]);
        } else {
            $uid = intval($uid);
            kisi_rehberi_save_dahili($uid, sanitize_text_field($_POST['dahili'] ?? ''));
            
            // BuddyPress alan adları ve field_id'leri (gorev ve unvan yer değiştirmiş: gorev→Unvan field_id=8, unvan→Görevi field_id=7)
            $bp_fields = [
                'departman' => ['name' => 'Departman', 'id' => null],
                'bolum' => ['name' => 'Bölüm', 'id' => null],
                'gorev' => ['name' => 'Unvan', 'id' => 8],
                'unvan' => ['name' => 'Görevi', 'id' => 7],
                'lokasyon' => ['name' => 'Lokasyon', 'id' => null],
            ];
            
            foreach (['departman', 'bolum', 'gorev', 'unvan', 'lokasyon'] as $f) {
                if (isset($_POST[$f])) {
                    $value = sanitize_text_field($_POST[$f]);
                    update_user_meta($uid, $f, $value);
                    
                    // BuddyPress'e kaydet
                    if (function_exists('xprofile_set_field_data') && isset($bp_fields[$f])) {
                        $field_info = $bp_fields[$f];
                        $field_id = null;
                        
                        // Önce field_id kullan, yoksa alan adından bul
                        if (!empty($field_info['id'])) {
                            $field_id = $field_info['id'];
                        } else {
                            $field_id = xprofile_get_field_id_from_name($field_info['name']);
                        }
                        
                        if ($field_id) {
                            xprofile_set_field_data($field_id, $uid, $value);
                        }
                    }
                }
            }
            if (!empty($_POST['display_name'])) wp_update_user(['ID' => $uid, 'display_name' => sanitize_text_field($_POST['display_name'])]);
            if (!empty($_POST['user_email']) && is_email($_POST['user_email'])) wp_update_user(['ID' => $uid, 'user_email' => sanitize_email($_POST['user_email'])]);
        }
        kisi_rehberi_clear_cache();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Güncellendi!</p></div>';
    }
    
    // Özel ekle
    if (isset($_POST['kisi_rehberi_ozel_ekle'])) {
        check_admin_referer('kisi_rehberi_ozel_ekle');
        $wpdb->insert($wpdb->prefix . 'kisi_rehberi_ozel', [
            'display_name' => sanitize_text_field($_POST['ozel_display_name'] ?? 'Yeni'),
            'user_email' => sanitize_email($_POST['ozel_user_email'] ?? ''),
            'dahili' => sanitize_text_field($_POST['ozel_dahili'] ?? ''),
            'lokasyon' => sanitize_text_field($_POST['ozel_lokasyon'] ?? ''),
            'departman' => sanitize_text_field($_POST['ozel_departman'] ?? ''),
            'bolum' => sanitize_text_field($_POST['ozel_bolum'] ?? ''),
            'unvan' => sanitize_text_field($_POST['ozel_unvan'] ?? ''),
            'gorev' => sanitize_text_field($_POST['ozel_gorev'] ?? ''),
        ]);
        kisi_rehberi_clear_cache();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Eklendi!</p></div>';
    }
    
    // Özel sil
    if (isset($_POST['kisi_rehberi_ozel_sil'], $_POST['ozel_id'])) {
        check_admin_referer('kisi_rehberi_ozel_sil');
        $wpdb->delete($wpdb->prefix . 'kisi_rehberi_ozel', ['id' => intval($_POST['ozel_id'])]);
        kisi_rehberi_clear_cache();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Silindi!</p></div>';
    }
    
    // Excel
    if (isset($_POST['kisi_rehberi_export_excel'])) { check_admin_referer('kisi_rehberi_export'); kisi_rehberi_export_excel(); }
    if (isset($_FILES['import_excel']) && $_FILES['import_excel']['error'] === UPLOAD_ERR_OK) { check_admin_referer('kisi_rehberi_import'); kisi_rehberi_import_excel($_FILES['import_excel']); }
    
    $users = kisi_rehberi_get_all_users(false);
    
    // Benzersiz departman, bölüm ve lokasyon listelerini al
    $departmanlar = [];
    $bolumler = [];
    $lokasyonlar = [];
    foreach ($users as $u) {
        if (!empty($u['departman']) && !in_array($u['departman'], $departmanlar)) $departmanlar[] = $u['departman'];
        if (!empty($u['bolum']) && !in_array($u['bolum'], $bolumler)) $bolumler[] = $u['bolum'];
        if (!empty($u['lokasyon']) && !in_array($u['lokasyon'], $lokasyonlar)) $lokasyonlar[] = $u['lokasyon'];
    }
    sort($departmanlar);
    sort($bolumler);
    sort($lokasyonlar);
    ?>
    <div class="wrap">
        <h1 style="color:#19468D;margin-bottom:20px;">📞 Kişi Rehberi</h1>
        
        <div style="background:#fff;border:1px solid #ddd;border-radius:6px;padding:15px;margin-bottom:20px;display:flex;gap:15px;flex-wrap:wrap;align-items:center;">
            <form method="post"><?php wp_nonce_field('kisi_rehberi_export'); ?><button type="submit" name="kisi_rehberi_export_excel" class="button" style="background:#28a745;border-color:#28a745;color:#fff;">⬇️ Excel</button></form>
            <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:center;"><?php wp_nonce_field('kisi_rehberi_import'); ?><input type="file" name="import_excel" accept=".xlsx,.xls" style="padding:5px;"/><button type="submit" class="button button-primary">⬆️ Aktar</button></form>
            <div style="margin-left:auto;"><code>[kisi_rehberi]</code> <code>[kisi_rehberi_arama]</code></div>
        </div>
        
        <div style="background:#fff;border:1px solid #ddd;border-radius:6px;padding:15px;margin-bottom:15px;">
            <div style="display:flex;gap:15px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">
                <input type="text" id="admin-kisi-ara" placeholder="🔍 Ara..." style="width:300px;padding:10px;border:1px solid #ddd;border-radius:6px;"/>
                <select id="admin-kisi-sirala" style="padding:10px;border:1px solid #ddd;border-radius:6px;min-width:180px;">
                    <option value="alfabetik-az">📝 Alfabetik (A-Z)</option>
                    <option value="alfabetik-za">📝 Alfabetik (Z-A)</option>
                    <option value="son-eklenen">🆕 Son Eklenenler</option>
                </select>
                <select id="admin-kisi-tip" style="padding:10px;border:1px solid #ddd;border-radius:6px;min-width:150px;">
                    <option value="tumu">👥 Tümü</option>
                    <option value="normal">👤 Normal</option>
                    <option value="ozel">⭐ Özel</option>
                    <option value="gizli">🚫 Gizli</option>
                </select>
                <button type="button" id="admin-kisi-filtre-temizle" class="button" style="background:#6c757d;border-color:#6c757d;color:#fff;">🔄 Temizle</button>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;padding-top:10px;border-top:1px solid #eee;">
                <label style="font-weight:600;color:#666;">Boş Alanlar:</label>
                <label style="cursor:pointer;display:flex;align-items:center;gap:5px;"><input type="checkbox" id="filtre-dahili-bos" class="filtre-bos"/> 📞 Dahili Boş</label>
                <label style="cursor:pointer;display:flex;align-items:center;gap:5px;"><input type="checkbox" id="filtre-email-bos" class="filtre-bos"/> ✉️ E-posta Boş</label>
                <label style="cursor:pointer;display:flex;align-items:center;gap:5px;"><input type="checkbox" id="filtre-lokasyon-bos" class="filtre-bos"/> 📍 Lokasyon Boş</label>
                <label style="cursor:pointer;display:flex;align-items:center;gap:5px;"><input type="checkbox" id="filtre-departman-bos" class="filtre-bos"/> 🏢 Departman Boş</label>
                <label style="cursor:pointer;display:flex;align-items:center;gap:5px;"><input type="checkbox" id="filtre-bolum-bos" class="filtre-bos"/> 📁 Bölüm Boş</label>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;padding-top:10px;border-top:1px solid #eee;margin-top:10px;">
                <label style="font-weight:600;color:#666;">Filtrele:</label>
                <select id="filtre-departman" style="padding:8px;border:1px solid #ddd;border-radius:6px;min-width:150px;">
                    <option value="">🏢 Tüm Departmanlar</option>
                    <?php foreach ($departmanlar as $d): ?>
                        <option value="<?php echo esc_attr($d); ?>"><?php echo esc_html($d); ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="filtre-bolum" style="padding:8px;border:1px solid #ddd;border-radius:6px;min-width:150px;">
                    <option value="">📁 Tüm Bölümler</option>
                    <?php foreach ($bolumler as $b): ?>
                        <option value="<?php echo esc_attr($b); ?>"><?php echo esc_html($b); ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="filtre-lokasyon" style="padding:8px;border:1px solid #ddd;border-radius:6px;min-width:150px;">
                    <option value="">📍 Tüm Lokasyonlar</option>
                    <?php foreach ($lokasyonlar as $l): ?>
                        <option value="<?php echo esc_attr($l); ?>"><?php echo esc_html($l); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        
        <div style="background:#fff;border:1px solid #ddd;border-radius:6px;overflow:hidden;">
            <table class="wp-list-table widefat striped" id="kisi-table" style="table-layout:auto;">
                <thead>
                    <tr style="background:#19468D;">
                        <th style="width:35px;color:#fff;padding:10px;"></th>
                        <th style="color:#fff;padding:10px;">Ad Soyad</th>
                        <th style="color:#fff;padding:10px;">E-Posta</th>
                        <th style="min-width:80px;color:#fff;padding:10px;">Dahili</th>
                        <th style="color:#fff;padding:10px;">Lokasyon</th>
                        <th style="color:#fff;padding:10px;">Departman</th>
                        <th style="color:#fff;padding:10px;">Bölüm</th>
                        <th style="color:#fff;padding:10px;">Görev</th>
                        <th style="color:#fff;padding:10px;">Unvan</th>
                        <th style="width:120px;color:#fff;padding:10px;">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): $is_c = !empty($u['is_custom']); $is_h = !empty($u['is_hidden']); 
                        $user_id_val = $is_c ? 'ozel_' . $u['ozel_id'] : $u['id'];
                        $dahili_bos = empty($u['dahili']);
                        $email_bos = empty($u['user_email']);
                        $lokasyon_bos = empty($u['lokasyon']);
                        $departman_bos = empty($u['departman']);
                        $bolum_bos = empty($u['bolum']);
                    ?>
                    <tr class="kisi-row" 
                        data-s="<?php echo esc_attr(mb_strtolower($u['display_name'].$u['user_email'].$u['dahili'].$u['lokasyon'].$u['departman'].$u['bolum'],'UTF-8')); ?>"
                        data-id="<?php echo esc_attr($user_id_val); ?>"
                        data-tip="<?php echo $is_c ? 'ozel' : 'normal'; ?>"
                        data-gizli="<?php echo $is_h ? '1' : '0'; ?>"
                        data-dahili-bos="<?php echo $dahili_bos ? '1' : '0'; ?>"
                        data-email-bos="<?php echo $email_bos ? '1' : '0'; ?>"
                        data-lokasyon-bos="<?php echo $lokasyon_bos ? '1' : '0'; ?>"
                        data-departman-bos="<?php echo $departman_bos ? '1' : '0'; ?>"
                        data-bolum-bos="<?php echo $bolum_bos ? '1' : '0'; ?>"
                        data-departman="<?php echo esc_attr($u['departman'] ?: ''); ?>"
                        data-bolum="<?php echo esc_attr($u['bolum'] ?: ''); ?>"
                        data-lokasyon="<?php echo esc_attr($u['lokasyon'] ?: ''); ?>"
                        data-name="<?php echo esc_attr(mb_strtolower($u['display_name'], 'UTF-8')); ?>"
                        style="<?php echo $is_h?'background:#fef2f2!important;':''; ?>">
                        <td style="padding:6px;"><img src="<?php echo esc_url($u['avatar_url']); ?>" style="width:30px;height:30px;border-radius:50%;object-fit:cover;border:2px solid <?php echo $is_h?'#dc2626':'#19468D'; ?>;"/></td>
                        <td style="padding:8px;white-space:normal;word-break:normal;overflow-wrap:break-word;max-width:200px;"><span class="sh"><?php echo esc_html($u['display_name']); ?><?php if($is_c):?><span style="background:#19468D;color:#fff;font-size:9px;padding:1px 4px;border-radius:2px;margin-left:4px;">ÖZEL</span><?php endif;?><?php if($is_h):?><span style="background:#dc2626;color:#fff;font-size:9px;padding:1px 4px;border-radius:2px;margin-left:4px;">GİZLİ</span><?php endif;?></span><input type="text" class="ed" name="display_name" value="<?php echo esc_attr($u['display_name']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:180px;"><span class="sh"><a href="mailto:<?php echo esc_attr($u['user_email']); ?>"><?php echo esc_html(kisi_rehberi_shorten_email($u['user_email'])); ?></a></span><input type="email" class="ed" name="user_email" value="<?php echo esc_attr($u['user_email']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;white-space:normal;word-break:normal;overflow-wrap:break-word;max-width:120px;"><span class="sh"><?php echo esc_html($u['dahili']?:'-'); ?></span><input type="text" class="ed" name="dahili" value="<?php echo esc_attr($u['dahili']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;"><span class="sh"><?php echo esc_html($u['lokasyon']?:'-'); ?></span><input type="text" class="ed" name="lokasyon" value="<?php echo esc_attr($u['lokasyon']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;"><span class="sh"><?php echo esc_html($u['departman']?:'-'); ?></span><input type="text" class="ed" name="departman" value="<?php echo esc_attr($u['departman']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;"><span class="sh"><?php echo esc_html($u['bolum']?:'-'); ?></span><input type="text" class="ed" name="bolum" value="<?php echo esc_attr($u['bolum']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;"><span class="sh"><?php echo esc_html($u['unvan']?:'-'); ?></span><input type="text" class="ed" name="unvan" value="<?php echo esc_attr($u['unvan']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;"><span class="sh"><?php echo esc_html($u['gorev']?:'-'); ?></span><input type="text" class="ed" name="gorev" value="<?php echo esc_attr($u['gorev']); ?>" style="display:none;width:100%;padding:4px;"/></td>
                        <td style="padding:8px;">
                            <div class="sh" style="display:flex;gap:4px;">
                                <button type="button" class="button button-small eb" style="background:#19468D;border-color:#19468D;color:#fff;padding:0 6px;">✏️</button>
                                <?php if(!$is_c): ?><a href="<?php echo wp_nonce_url(admin_url('admin.php?page=kisi-rehberi&action=toggle_hidden&user_id='.$u['id']),'kisi_toggle_hidden'); ?>" class="button button-small" style="<?php echo $is_h?'background:#28a745;border-color:#28a745;':'background:#dc2626;border-color:#dc2626;'; ?>color:#fff;padding:0 6px;"><?php echo $is_h?'👁️':'🚫'; ?></a>
                                <?php else: ?><form method="post" style="display:inline;" onsubmit="return confirm('Sil?');"><?php wp_nonce_field('kisi_rehberi_ozel_sil'); ?><input type="hidden" name="ozel_id" value="<?php echo $u['ozel_id']; ?>"/><button type="submit" name="kisi_rehberi_ozel_sil" class="button button-small" style="background:#dc2626;border-color:#dc2626;color:#fff;padding:0 6px;">🗑️</button></form><?php endif; ?>
                            </div>
                            <form method="post" class="ed" style="display:none;"><?php wp_nonce_field('kisi_rehberi_kisi_guncelle'); ?><input type="hidden" name="edit_user_id" value="<?php echo esc_attr($u['id']); ?>"/><button type="submit" name="kisi_rehberi_kisi_guncelle" class="button button-small" style="background:#28a745;border-color:#28a745;color:#fff;padding:0 6px;">✓</button><button type="button" class="button button-small cb" style="padding:0 6px;">✕</button></form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <div style="background:#fff;border:1px solid #ddd;border-radius:6px;padding:15px;margin-top:20px;">
            <h3 style="margin:0 0 10px;color:#19468D;">➕ Özel Kişi Ekle</h3>
            <form method="post"><?php wp_nonce_field('kisi_rehberi_ozel_ekle'); ?>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;">
                    <input type="text" name="ozel_display_name" placeholder="Ad Soyad *" required style="padding:8px;"/>
                    <input type="email" name="ozel_user_email" placeholder="E-Posta" style="padding:8px;"/>
                    <input type="text" name="ozel_dahili" placeholder="Dahili" style="padding:8px;"/>
                    <input type="text" name="ozel_lokasyon" placeholder="Lokasyon" style="padding:8px;"/>
                    <input type="text" name="ozel_departman" placeholder="Departman" style="padding:8px;"/>
                    <input type="text" name="ozel_bolum" placeholder="Bölüm" style="padding:8px;"/>
                    <input type="text" name="ozel_unvan" placeholder="Unvan" style="padding:8px;"/>
                    <input type="text" name="ozel_gorev" placeholder="Görev" style="padding:8px;"/>
                </div>
                <button type="submit" name="kisi_rehberi_ozel_ekle" class="button button-primary" style="margin-top:10px;background:#28a745;border-color:#28a745;">Ekle</button>
            </form>
        </div>
        <p style="margin-top:10px;color:#666;font-size:12px;">Toplam: <?php echo count($users); ?> | <span style="color:#dc2626;">Kırmızı = Gizli</span></p>
    </div>
    <script>
    jQuery(function($){
        // Düzenleme
        $(document).on('click','.eb',function(){
            var r=$(this).closest('tr');
            r.find('.sh').hide();
            r.find('.ed').show();
            r.find('input.ed').each(function(){
                var f=$(this).closest('tr').find('form.ed'),n=$(this).attr('name'),v=$(this).val();
                if(!f.find('input[name="'+n+'"]').length)f.append('<input type="hidden" name="'+n+'" value="'+v+'" class="fi"/>');
            });
            r.find('input.ed').on('input',function(){
                var n=$(this).attr('name'),v=$(this).val();
                $(this).closest('tr').find('form.ed input[name="'+n+'"]').val(v);
            });
        });
        $(document).on('click','.cb',function(){
            var r=$(this).closest('tr');
            r.find('.sh').show();
            r.find('.ed').hide();
            r.find('.fi').remove();
        });
        
        // Filtreleme ve Sıralama
        var aramaTimeout;
        var allRows = $('.kisi-row').toArray();
        var originalOrder = allRows.map(function(r,i){return {row:r,index:i};});
        
        function applyFilters(){
            var arama = $('#admin-kisi-ara').val().toLowerCase();
            var tip = $('#admin-kisi-tip').val();
            var dahiliBos = $('#filtre-dahili-bos').is(':checked');
            var emailBos = $('#filtre-email-bos').is(':checked');
            var lokasyonBos = $('#filtre-lokasyon-bos').is(':checked');
            var departmanBos = $('#filtre-departman-bos').is(':checked');
            var bolumBos = $('#filtre-bolum-bos').is(':checked');
            var departman = $('#filtre-departman').val();
            var bolum = $('#filtre-bolum').val();
            var lokasyon = $('#filtre-lokasyon').val();
            
            $('.kisi-row').each(function(){
                var $row = $(this);
                var show = true;
                
                // Arama
                if(arama && $row.data('s').indexOf(arama) === -1) show = false;
                
                // Tip
                if(tip === 'normal' && $row.data('tip') !== 'normal') show = false;
                if(tip === 'ozel' && $row.data('tip') !== 'ozel') show = false;
                if(tip === 'gizli' && $row.data('gizli') !== '1') show = false;
                if(tip === 'tumu') {} // Tümü seçiliyse tip kontrolü yok
                
                // Boş alanlar
                if(dahiliBos && $row.data('dahili-bos') !== '1') show = false;
                if(emailBos && $row.data('email-bos') !== '1') show = false;
                if(lokasyonBos && $row.data('lokasyon-bos') !== '1') show = false;
                if(departmanBos && $row.data('departman-bos') !== '1') show = false;
                if(bolumBos && $row.data('bolum-bos') !== '1') show = false;
                
                // Departman/Bölüm/Lokasyon filtreleri
                if(departman && $row.data('departman') !== departman) show = false;
                if(bolum && $row.data('bolum') !== bolum) show = false;
                if(lokasyon && $row.data('lokasyon') !== lokasyon) show = false;
                
                $row.toggle(show);
            });
            
            // Sıralama
            var siralama = $('#admin-kisi-sirala').val();
            var tbody = $('.kisi-row').closest('tbody');
            var visibleRows = $('.kisi-row:visible').toArray();
            
            if(siralama === 'alfabetik-az'){
                visibleRows.sort(function(a,b){
                    var aName = $(a).data('name') || '';
                    var bName = $(b).data('name') || '';
                    return aName.localeCompare(bName, 'tr');
                });
            } else if(siralama === 'alfabetik-za'){
                visibleRows.sort(function(a,b){
                    var aName = $(a).data('name') || '';
                    var bName = $(b).data('name') || '';
                    return bName.localeCompare(aName, 'tr');
                });
            } else if(siralama === 'son-eklenen'){
                visibleRows.sort(function(a,b){
                    var aId = $(a).data('id') || '';
                    var bId = $(b).data('id') || '';
                    // ID'yi sayıya çevir (ozel_ prefix'ini kaldır)
                    var aNum = parseInt(aId.toString().replace('ozel_','')) || 0;
                    var bNum = parseInt(bId.toString().replace('ozel_','')) || 0;
                    return bNum - aNum; // Büyükten küçüğe
                });
            }
            
            // Sıralanmış satırları ekle
            var fragment = document.createDocumentFragment();
            visibleRows.forEach(function(row){
                fragment.appendChild(row);
            });
            tbody[0].appendChild(fragment);
            
            // Görünmeyen satırları en alta taşı
            $('.kisi-row:hidden').appendTo(tbody);
        }
        
        // Arama
        $('#admin-kisi-ara').on('keyup',function(){
            clearTimeout(aramaTimeout);
            aramaTimeout = setTimeout(applyFilters, 100);
        });
        
        // Filtre değişiklikleri
        $('#admin-kisi-sirala, #admin-kisi-tip, #filtre-departman, #filtre-bolum, #filtre-lokasyon').on('change', applyFilters);
        $('.filtre-bos').on('change', applyFilters);
        
        // Temizle
        $('#admin-kisi-filtre-temizle').on('click', function(){
            $('#admin-kisi-ara').val('');
            $('#admin-kisi-sirala').val('alfabetik-az');
            $('#admin-kisi-tip').val('tumu');
            $('.filtre-bos').prop('checked', false);
            $('#filtre-departman, #filtre-bolum, #filtre-lokasyon').val('');
            applyFilters();
        });
        
        // İlk yüklemede sıralama uygula
        applyFilters();
    });
    </script>
    <?php
}

// Excel Export
function kisi_rehberi_export_excel() {
    if (!class_exists('PhpOffice\PhpSpreadsheet\Spreadsheet')) return;
    
    // Excel çıktısını bozan uyarıları sustur ve çıktıyı temizle
    $old_display = ini_get('display_errors');
    $old_level   = error_reporting();
    @ini_set('display_errors', '0');
    error_reporting(E_ERROR | E_PARSE);
    while (ob_get_length()) { ob_end_clean(); }
    
    $users = kisi_rehberi_get_all_users(false);
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet()->setTitle('Kisi Rehberi');
    
    $headers = ['Ad Soyad', 'E-Posta', 'Dahili', 'Lokasyon', 'Departman', 'Bölüm', 'Görev', 'Unvan'];
    foreach ($headers as $i => $h) {
        $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $sheet->setCellValue($col . '1', $h)->getColumnDimension($col)->setAutoSize(true);
    }
    $sheet->getStyle('A1:H1')->getFont()->setBold(true);
    
    $row = 2;
    foreach ($users as $u) {
        if (!empty($u['is_hidden'])) continue;
        $sheet->setCellValue('A'.$row, $u['display_name'])->setCellValue('B'.$row, $u['user_email'])->setCellValueExplicit('C'.$row, $u['dahili'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING)->setCellValue('D'.$row, $u['lokasyon'])->setCellValue('E'.$row, $u['departman'])->setCellValue('F'.$row, $u['bolum'])->setCellValue('G'.$row, $u['unvan'])->setCellValue('H'.$row, $u['gorev']);
        $row++;
    }
    
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="kisi_rehberi_'.date('Ymd_His').'.xlsx"');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
    
    // Çıkarken önceki hata ayarlarını geri yükle
    if ($old_display !== false) @ini_set('display_errors', $old_display);
    error_reporting($old_level);
    exit;
}

// Excel Import
function kisi_rehberi_import_excel($file) {
    if (!class_exists('PhpOffice\PhpSpreadsheet\IOFactory')) return;
    try {
        // Import sırasında da uyarılar dosya okumayı bozmasın
        $old_display = ini_get('display_errors');
        $old_level   = error_reporting();
        @ini_set('display_errors', '0');
        error_reporting(E_ERROR | E_PARSE);

        $data = \PhpOffice\PhpSpreadsheet\IOFactory::load($file['tmp_name'])->getActiveSheet()->toArray();
        $updated = 0;
        for ($i = 1; $i < count($data); $i++) {
            $r = $data[$i]; $email = sanitize_email($r[1] ?? '');
            if (!$email) continue;
            $user = get_user_by('email', $email);
            if (!$user) continue;
            if ($r[0]) wp_update_user(['ID' => $user->ID, 'display_name' => sanitize_text_field($r[0])]);
            if (isset($r[2])) kisi_rehberi_save_dahili($user->ID, sanitize_text_field($r[2]));
            
            // BuddyPress alan adları ve field_id'leri (gorev ve unvan yer değiştirmiş: gorev→Unvan field_id=8, unvan→Görevi field_id=7)
            $bp_fields = [
                'lokasyon' => ['name' => 'Lokasyon', 'id' => null],
                'departman' => ['name' => 'Departman', 'id' => null],
                'bolum' => ['name' => 'Bölüm', 'id' => null],
                'gorev' => ['name' => 'Unvan', 'id' => 8],
                'unvan' => ['name' => 'Görevi', 'id' => 7],
            ];
            
            $excel_fields = [
                3 => 'lokasyon',
                4 => 'departman',
                5 => 'bolum',
                6 => 'unvan',
                7 => 'gorev',
            ];
            
            foreach ($excel_fields as $col => $field) {
                if (isset($r[$col])) {
                    $value = sanitize_text_field($r[$col]);
                    update_user_meta($user->ID, $field, $value);
                    
                    // BuddyPress'e kaydet
                    if (function_exists('xprofile_set_field_data') && isset($bp_fields[$field])) {
                        $field_info = $bp_fields[$field];
                        $field_id = null;
                        
                        // Önce field_id kullan, yoksa alan adından bul
                        if (!empty($field_info['id'])) {
                            $field_id = $field_info['id'];
                        } else {
                            $field_id = xprofile_get_field_id_from_name($field_info['name']);
                        }
                        
                        if ($field_id) {
                            xprofile_set_field_data($field_id, $user->ID, $value);
                        }
                    }
                }
            }
            $updated++;
        }
        kisi_rehberi_clear_cache();
        if ($old_display !== false) @ini_set('display_errors', $old_display);
        error_reporting($old_level);
        echo '<div class="notice notice-success"><p>✅ '.$updated.' güncellendi.</p></div>';
    } catch (Exception $e) { echo '<div class="notice notice-error"><p>Hata: '.esc_html($e->getMessage()).'</p></div>'; }
}

// Ayarlar Sayfası - DÜZELTİLDİ
function kisi_rehberi_ayarlar_page() {
    global $wpdb;
    
    // İşlemler
    if (isset($_POST['kisi_rehberi_clear_cache']) && check_admin_referer('kisi_rehberi_ayarlar')) {
        kisi_rehberi_clear_cache();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Cache temizlendi!</p></div>';
    }
    
    if (isset($_POST['kisi_rehberi_create_tables']) && check_admin_referer('kisi_rehberi_ayarlar')) {
        kisi_rehberi_create_tables();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Tablolar oluşturuldu!</p></div>';
    }
    
    // Tümünü İşle butonları
    $sync_fields = ['dahili' => 'Dahili', 'lokasyon' => 'Lokasyon', 'departman' => 'Departman', 'bolum' => 'Bölüm', 'unvan' => 'Unvan', 'gorev' => 'Görev'];
    foreach ($sync_fields as $field_key => $field_name) {
        if (isset($_POST['kisi_rehberi_sync_' . $field_key]) && check_admin_referer('kisi_rehberi_ayarlar')) {
            $count = kisi_rehberi_sync_field_to_profiles($field_key);
            echo '<div class="notice notice-success is-dismissible"><p>✅ ' . esc_html($field_name) . ' alanı ' . $count . ' kullanıcıya işlendi!</p></div>';
        }
    }
    if (isset($_POST['kisi_rehberi_sync_all']) && check_admin_referer('kisi_rehberi_ayarlar')) {
        $total = 0;
        foreach ($sync_fields as $field_key => $field_name) {
            $total += kisi_rehberi_sync_field_to_profiles($field_key);
        }
        echo '<div class="notice notice-success is-dismissible"><p>✅ Tüm alanlar işlendi! Toplam: ' . $total . ' güncelleme</p></div>';
    }
    
    if (isset($_POST['kisi_rehberi_ayarlar_kaydet']) && check_admin_referer('kisi_rehberi_ayarlar')) {
        $new_ayarlar = [
            'roller' => isset($_POST['roller']) ? array_map('sanitize_text_field', (array)$_POST['roller']) : [],
            'sadece_dahili_olanlar' => !empty($_POST['sadece_dahili_olanlar']) ? 1 : 0,
            'gorunum_modu' => sanitize_text_field($_POST['gorunum_modu'] ?? 'tablo'),
            'default_avatar' => esc_url_raw($_POST['default_avatar'] ?? ''),
        ];
        update_option('kisi_rehberi_ayarlar', $new_ayarlar);
        kisi_rehberi_clear_cache();
        echo '<div class="notice notice-success is-dismissible"><p>✅ Ayarlar kaydedildi!</p></div>';
    }
    
    $ayarlar = get_option('kisi_rehberi_ayarlar', []);
    global $wp_roles;
    $t1 = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}kisi_rehberi_ozel'");
    $t2 = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}kisi_rehberi_gizli'");
    ?>
    <div class="wrap">
        <h1 style="color:#19468D;margin-bottom:20px;">⚙️ Kişi Rehberi Ayarları</h1>
        
        <div style="display:flex;flex-wrap:wrap;gap:20px;">
            <!-- Ayarlar -->
            <div style="flex:1;min-width:350px;background:#fff;border:1px solid #ddd;border-radius:8px;padding:25px;">
                <h2 style="margin:0 0 20px;color:#19468D;font-size:18px;border-bottom:2px solid #19468D;padding-bottom:10px;">📋 Genel Ayarlar</h2>
                
                <form method="post">
                    <?php wp_nonce_field('kisi_rehberi_ayarlar'); ?>
                    
                    <table class="form-table" style="margin:0;">
                        <tr>
                            <th style="padding:15px 0;width:150px;">Gösterilecek Roller</th>
                            <td style="padding:15px 0;">
                                <div style="max-height:180px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:10px;">
                                    <?php foreach ($wp_roles->get_names() as $key => $name): ?>
                                        <label style="display:block;margin-bottom:6px;cursor:pointer;">
                                            <input type="checkbox" name="roller[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, (array)($ayarlar['roller'] ?? []))); ?> />
                                            <?php echo esc_html($name); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description">Boş = Tüm roller</p>
                            </td>
                        </tr>
                        <tr>
                            <th style="padding:15px 0;">Sadece Dahili Olanlar</th>
                            <td style="padding:15px 0;">
                                <label>
                                    <input type="checkbox" name="sadece_dahili_olanlar" value="1" <?php checked(!empty($ayarlar['sadece_dahili_olanlar'])); ?> />
                                    Frontend için
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th style="padding:15px 0;">Frontend Görünüm</th>
                            <td style="padding:15px 0;">
                                <select name="gorunum_modu" style="width:150px;padding:6px;">
                                    <option value="tablo" <?php selected(($ayarlar['gorunum_modu'] ?? 'tablo'), 'tablo'); ?>>📊 Tablo</option>
                                    <option value="kart" <?php selected(($ayarlar['gorunum_modu'] ?? ''), 'kart'); ?>>🃏 Kart</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th style="padding:15px 0;">Varsayılan Görsel</th>
                            <td style="padding:15px 0;">
                                <div style="display:flex;gap:10px;align-items:center;">
                                    <input type="text" name="default_avatar" id="default_avatar" value="<?php echo esc_attr($ayarlar['default_avatar'] ?? ''); ?>" style="flex:1;padding:8px;" placeholder="URL veya medya yükle" />
                                    <button type="button" class="button" id="upload_avatar_btn">📷 Seç</button>
                                </div>
                                <?php if (!empty($ayarlar['default_avatar'])): ?>
                                    <div style="margin-top:10px;">
                                        <img src="<?php echo esc_url($ayarlar['default_avatar']); ?>" style="width:50px;height:50px;border-radius:50%;object-fit:cover;border:2px solid #19468D;" />
                                    </div>
                                <?php endif; ?>
                                <p class="description">Görseli olmayan kullanıcılar için</p>
                            </td>
                        </tr>
                    </table>
                    
                    <p style="margin-top:20px;">
                        <input type="submit" name="kisi_rehberi_ayarlar_kaydet" class="button button-primary" value="💾 Kaydet" style="padding:8px 25px;" />
                    </p>
                </form>
            </div>
            
            <!-- Araçlar -->
            <div style="width:320px;">
                <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px;margin-bottom:15px;">
                    <h2 style="margin:0 0 15px;color:#19468D;font-size:16px;">🔗 Kısa Kodlar</h2>
                    <p><code>[kisi_rehberi]</code> - Liste</p>
                    <p><code>[kisi_rehberi_arama]</code> - Arama</p>
                    <p style="margin-top:10px;padding:10px;background:#f0f0f1;border-radius:4px;font-size:12px;word-break:break-all;">
                        <strong>Embed:</strong><br><?php echo home_url('/?kisi_rehberi_embed=1'); ?>
                    </p>
                </div>
                
                <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px;">
                    <h2 style="margin:0 0 15px;color:#19468D;font-size:16px;">🛠️ Araçlar</h2>
                    
                    <form method="post" style="margin-bottom:10px;">
                        <?php wp_nonce_field('kisi_rehberi_ayarlar'); ?>
                        <button type="submit" name="kisi_rehberi_clear_cache" class="button" style="width:100%;padding:10px;background:#f0ad4e;border-color:#f0ad4e;color:#fff;">
                            🗑️ Cache Temizle
                        </button>
                    </form>
                    
                    <form method="post">
                        <?php wp_nonce_field('kisi_rehberi_ayarlar'); ?>
                        <button type="submit" name="kisi_rehberi_create_tables" class="button" style="width:100%;padding:10px;background:#5bc0de;border-color:#5bc0de;color:#fff;">
                            🔧 Tablo Oluştur
                        </button>
                    </form>
                    
                    <div style="margin-top:15px;padding:10px;background:#f9f9f9;border-radius:4px;font-size:12px;">
                        <strong>Tablo Durumu:</strong><br>
                        <?php echo $t1 ? '✅' : '❌'; ?> kisi_rehberi_ozel<br>
                        <?php echo $t2 ? '✅' : '❌'; ?> kisi_rehberi_gizli
                    </div>
                </div>
                
                <!-- Profillere İşle -->
                <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px;margin-top:15px;">
                    <h2 style="margin:0 0 15px;color:#19468D;font-size:16px;">📤 Profillere İşle</h2>
                    <p style="font-size:12px;color:#666;margin-bottom:15px;">Tablodaki verileri kullanıcı profillerine (user_meta + BuddyPress) kaydet.</p>
                    
                    <form method="post" style="margin-bottom:10px;">
                        <?php wp_nonce_field('kisi_rehberi_ayarlar'); ?>
                        <button type="submit" name="kisi_rehberi_sync_all" class="button" style="width:100%;padding:10px;background:#28a745;border-color:#28a745;color:#fff;font-weight:bold;" onclick="return confirm('Tüm alanlar profillere işlenecek. Devam?');">
                            🔄 TÜMÜNÜ İŞLE
                        </button>
                    </form>
                    
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px;">
                        <?php 
                        $sync_btns = [
                            'dahili' => ['📞', 'Dahili'],
                            'lokasyon' => ['📍', 'Lokasyon'],
                            'departman' => ['🏢', 'Departman'],
                            'bolum' => ['📁', 'Bölüm'],
                            'unvan' => ['🏷️', 'Unvan'],
                            'gorev' => ['👤', 'Görev'],
                        ];
                        foreach ($sync_btns as $key => $info): ?>
                        <form method="post" style="margin:0;">
                            <?php wp_nonce_field('kisi_rehberi_ayarlar'); ?>
                            <button type="submit" name="kisi_rehberi_sync_<?php echo $key; ?>" class="button" style="width:100%;padding:6px;font-size:11px;" onclick="return confirm('<?php echo $info[1]; ?> alanı profillere işlenecek. Devam?');">
                                <?php echo $info[0] . ' ' . $info[1]; ?>
                            </button>
                        </form>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    jQuery(function($) {
        $('#upload_avatar_btn').click(function(e) {
            e.preventDefault();
            var frame = wp.media({ title: 'Görsel Seç', multiple: false });
            frame.on('select', function() {
                var url = frame.state().get('selection').first().toJSON().url;
                $('#default_avatar').val(url);
            });
            frame.open();
        });
    });
    </script>
    <?php
    wp_enqueue_media();
}

// Frontend Shortcode - HIZLANDIRILDI (DataTables olmadan basit arama)
add_shortcode('kisi_rehberi', function($atts) {
    $atts = shortcode_atts(['gorunum' => ''], $atts);
    $ayarlar = get_option('kisi_rehberi_ayarlar', []);
    $gorunum = $atts['gorunum'] ?: ($ayarlar['gorunum_modu'] ?? 'tablo');
    $users = kisi_rehberi_get_all_users(true);
    $user_favorites = is_user_logged_in() ? kisi_rehberi_get_user_favorites() : [];
    
    // Favorileri en üste taşı
    if (!empty($user_favorites)) {
        usort($users, function($a, $b) use ($user_favorites) {
            $a_id = !empty($a['is_custom']) ? 'ozel_' . $a['ozel_id'] : $a['id'];
            $b_id = !empty($b['is_custom']) ? 'ozel_' . $b['ozel_id'] : $b['id'];
            $a_fav = in_array($a_id, $user_favorites) ? 0 : 1;
            $b_fav = in_array($b_id, $user_favorites) ? 0 : 1;
            if ($a_fav === $b_fav) return strcasecmp($a['display_name'], $b['display_name']);
            return $a_fav - $b_fav;
        });
    }
    
    // JSON olarak kullanıcı verisini embed et (client-side arama için)
    $users_json = json_encode(array_map(function($u) {
        return [
            'n' => $u['display_name'],
            'e' => $u['user_email'],
            'd' => $u['dahili'],
            'dp' => $u['departman'],
            'b' => $u['bolum'],
            'u' => $u['unvan'],
            'g' => $u['gorev'],
            'l' => $u['lokasyon'],
            'a' => $u['avatar_url'],
            'p' => $u['profile_url'],
        ];
    }, $users), JSON_UNESCAPED_UNICODE);
    
    ob_start();
    ?>
    <div class="kisi-rehberi-wrapper">
        <div class="kisi-rehberi-arama-bolumu">
            <label for="kisi-rehberi-arama" style="font-weight:600;margin-bottom:6px;display:block;">🔍 Kişi Ara:</label>
            <div class="kisi-arama-wrapper" id="kisi-arama-wrapper">
                <input type="text" id="kisi-rehberi-arama" placeholder="Ad, e-posta, dahili..." style="width:100%;padding:12px 40px 12px 12px;border:1px solid #e3e7f4;border-radius:6px;font-size:14px;" />
                <span class="kisi-arama-spinner"></span>
            </div>
        </div>
        
        <?php if ($gorunum === 'kart'): 
        $is_logged = is_user_logged_in();
        ?>
        <div class="kisi-rehberi-kartlar" id="kisi-container">
            <?php foreach ($users as $u): 
            $fav_id = !empty($u['is_custom']) ? 'ozel_' . $u['ozel_id'] : $u['id'];
            $is_fav = in_array($fav_id, $user_favorites);
            ?>
            <div class="kisi-kart <?php echo $is_fav ? 'favori-kart' : ''; ?>">
                <?php if($is_logged): ?><button type="button" class="kisi-favori-btn kart <?php echo $is_fav ? 'aktif' : ''; ?>" data-id="<?php echo esc_attr($fav_id); ?>" title="<?php echo $is_fav ? 'Favorilerden Çıkar' : 'Favorilere Ekle'; ?>"><?php echo $is_fav ? '⭐' : '☆'; ?></button><?php endif; ?>
                <a href="<?php echo esc_url($u['profile_url']); ?>" class="kisi-kart-link">
                    <div class="kisi-kart-avatar"><img src="<?php echo esc_url($u['avatar_url']); ?>"/></div>
                    <div class="kisi-kart-bilgi">
                        <h3 class="kisi-kart-isim"><?php echo esc_html($u['display_name']); ?></h3>
                        <?php if($u['unvan']):?><p class="kisi-kart-unvan"><?php echo esc_html($u['unvan']); ?></p><?php endif;?>
                        <?php if($u['bolum']):?><p class="kisi-kart-bolum"><?php echo esc_html($u['bolum']); ?></p><?php endif;?>
                        <?php if($u['gorev']):?><p class="kisi-kart-gorev">👤 <?php echo esc_html($u['gorev']); ?></p><?php endif;?>
                        <?php if($u['lokasyon']):?><p class="kisi-kart-lokasyon">📍 <?php echo esc_html($u['lokasyon']); ?></p><?php endif;?>
                        <?php if($u['user_email']):?><p class="kisi-kart-email">✉️ <?php echo esc_html(kisi_rehberi_shorten_email($u['user_email'])); ?></p><?php endif;?>
                        <?php if($u['dahili']):?><p class="kisi-kart-dahili">📞 <?php echo esc_html($u['dahili']); ?></p><?php endif;?>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: 
        $is_logged = is_user_logged_in();
        ?>
        <!-- Mobil Kart Görünümü -->
        <div class="kisi-rehberi-kartlar" id="kisi-container-mobile" style="display:none;">
            <?php foreach ($users as $u): 
            $fav_id = !empty($u['is_custom']) ? 'ozel_' . $u['ozel_id'] : $u['id'];
            $is_fav = in_array($fav_id, $user_favorites);
            ?>
            <div class="kisi-kart <?php echo $is_fav ? 'favori-kart' : ''; ?>">
                <?php if($is_logged): ?><button type="button" class="kisi-favori-btn kart <?php echo $is_fav ? 'aktif' : ''; ?>" data-id="<?php echo esc_attr($fav_id); ?>" title="<?php echo $is_fav ? 'Favorilerden Çıkar' : 'Favorilere Ekle'; ?>"><?php echo $is_fav ? '⭐' : '☆'; ?></button><?php endif; ?>
                <a href="<?php echo esc_url($u['profile_url']); ?>" class="kisi-kart-link">
                    <div class="kisi-kart-avatar"><img src="<?php echo esc_url($u['avatar_url']); ?>"/></div>
                    <div class="kisi-kart-bilgi">
                        <h3 class="kisi-kart-isim"><?php echo esc_html($u['display_name']); ?></h3>
                        <?php if($u['unvan']):?><p class="kisi-kart-unvan"><?php echo esc_html($u['unvan']); ?></p><?php endif;?>
                        <?php if($u['bolum']):?><p class="kisi-kart-bolum"><?php echo esc_html($u['bolum']); ?></p><?php endif;?>
                        <?php if($u['gorev']):?><p class="kisi-kart-gorev">👤 <?php echo esc_html($u['gorev']); ?></p><?php endif;?>
                        <?php if($u['lokasyon']):?><p class="kisi-kart-lokasyon">📍 <?php echo esc_html($u['lokasyon']); ?></p><?php endif;?>
                        <?php if($u['user_email']):?><p class="kisi-kart-email">✉️ <?php echo esc_html(kisi_rehberi_shorten_email($u['user_email'])); ?></p><?php endif;?>
                        <?php if($u['dahili']):?><p class="kisi-kart-dahili">📞 <?php echo esc_html($u['dahili']); ?></p><?php endif;?>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>
        
        <!-- Masaüstü Tablo Görünümü -->
        <table id="kisi-rehberi-table" class="kisi-rehberi-table">
            <thead><tr><th style="width:55px;"></th><th class="sortable" data-sort="name">Ad Soyad</th><th class="sortable" data-sort="email">E-Posta</th><th class="sortable" data-sort="dahili">Dahili</th><th class="sortable" data-sort="lokasyon">Lokasyon</th><th class="sortable" data-sort="departman">Departman</th><th class="sortable" data-sort="bolum">Bölüm</th><th class="sortable" data-sort="gorev">Görev</th><th class="sortable" data-sort="unvan">Unvan</th><?php if($is_logged): ?><th style="width:40px;">⭐</th><?php endif; ?></tr></thead>
            <tbody id="kisi-container">
                <?php foreach ($users as $u): 
                $fav_id = !empty($u['is_custom']) ? 'ozel_' . $u['ozel_id'] : $u['id'];
                $is_fav = in_array($fav_id, $user_favorites);
                ?>
                <tr class="<?php echo $is_fav ? 'favori-satir' : ''; ?>">
                    <td style="padding:6px;"><a href="<?php echo esc_url($u['profile_url']); ?>"><img src="<?php echo esc_url($u['avatar_url']); ?>" class="kisi-avatar"/></a></td>
                    <td><a href="<?php echo esc_url($u['profile_url']); ?>" class="kisi-isim-link"><?php echo esc_html($u['display_name']); ?></a></td>
                    <td class="kisi-email"><?php if($u['user_email']): ?><a href="mailto:<?php echo esc_attr($u['user_email']); ?>"><?php echo esc_html(kisi_rehberi_shorten_email($u['user_email'])); ?></a><button type="button" class="kisi-kopyala-btn" data-copy="<?php echo esc_attr($u['user_email']); ?>" title="Kopyala">📋</button><?php else: ?>-<?php endif; ?></td>
                    <td class="kisi-dahili"><?php echo $u['dahili'] ? '📞 '.esc_html($u['dahili']) : '-'; ?></td>
                    <td class="kisi-lokasyon"><?php echo esc_html($u['lokasyon']?:'-'); ?></td>
                    <td><?php echo esc_html($u['departman']?:'-'); ?></td>
                    <td><?php echo esc_html($u['bolum']?:'-'); ?></td>
                    <td><?php echo esc_html($u['unvan']?:'-'); ?></td>
                    <td><?php echo esc_html($u['gorev']?:'-'); ?></td>
                    <?php if($is_logged): ?><td style="text-align:center;"><button type="button" class="kisi-favori-btn <?php echo $is_fav ? 'aktif' : ''; ?>" data-id="<?php echo esc_attr($fav_id); ?>" title="<?php echo $is_fav ? 'Favorilerden Çıkar' : 'Favorilere Ekle'; ?>"><?php echo $is_fav ? '⭐' : '☆'; ?></button></td><?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    
    <script>
    (function(){
        var data = <?php echo $users_json; ?>;
        var input = document.getElementById('kisi-rehberi-arama');
        var wrapper = document.getElementById('kisi-arama-wrapper');
        var container = document.getElementById('kisi-container');
        var containerMobile = document.getElementById('kisi-container-mobile');
        var rows = container ? container.querySelectorAll('tr, .kisi-kart') : [];
        var rowsMobile = containerMobile ? containerMobile.querySelectorAll('.kisi-kart') : [];
        var allRows = Array.from(rows).concat(Array.from(rowsMobile));
        var timeout;
        
        function norm(s) {
            if (!s) return '';
            return s.toLowerCase().replace(/İ/g,'i').replace(/ı/g,'i').replace(/Ğ/g,'g').replace(/ğ/g,'g').replace(/Ü/g,'u').replace(/ü/g,'u').replace(/Ş/g,'s').replace(/ş/g,'s').replace(/Ö/g,'o').replace(/ö/g,'o').replace(/Ç/g,'c').replace(/ç/g,'c');
        }
        
        input.addEventListener('input', function() {
            clearTimeout(timeout);
            wrapper.classList.add('searching');
            timeout = setTimeout(function() {
                var q = norm(input.value);
                for (var i = 0; i < allRows.length; i++) {
                    if (i < data.length) {
                        var d = data[i];
                        var text = norm(d.n + d.e + d.d + d.dp + d.b + d.u + d.g + d.l);
                        allRows[i].style.display = (q === '' || text.indexOf(q) !== -1) ? '' : 'none';
                    }
                }
                wrapper.classList.remove('searching');
            }, 100);
        });
        
        // Favori toggle
        document.querySelectorAll('.kisi-favori-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var b = this;
                var id = b.getAttribute('data-id');
                b.disabled = true;
                
                fetch('<?php echo admin_url('admin-ajax.php'); ?>', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=kisi_rehberi_toggle_favori&favori_id=' + encodeURIComponent(id)
                })
                .then(function(r) { return r.json(); })
                .then(function(r) {
                    b.disabled = false;
                    if (r.success) {
                        var isFav = r.data.is_favorite;
                        b.textContent = isFav ? '⭐' : '☆';
                        b.classList.toggle('aktif', isFav);
                        b.title = isFav ? 'Favorilerden Çıkar' : 'Favorilere Ekle';
                    }
                })
                .catch(function() { b.disabled = false; });
            });
        });
        
        // Mail kopyala
        document.querySelectorAll('.kisi-kopyala-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var text = this.getAttribute('data-copy');
                navigator.clipboard.writeText(text).then(function() {
                    btn.textContent = '✓';
                    btn.style.color = '#28a745';
                    setTimeout(function() {
                        btn.textContent = '📋';
                        btn.style.color = '';
                    }, 1500);
                });
            });
        });
        
        // Tablo sıralama
        var table = document.getElementById('kisi-rehberi-table');
        if (table) {
            var tbody = table.querySelector('tbody');
            var headers = table.querySelectorAll('thead th.sortable');
            var currentSort = { column: null, direction: null };
            
            // Türkçe karakterleri normalize et
            function normalizeForSort(str) {
                if (!str) return '';
                return String(str).toLowerCase()
                    .replace(/İ/g, 'i').replace(/ı/g, 'i')
                    .replace(/Ğ/g, 'g').replace(/ğ/g, 'g')
                    .replace(/Ü/g, 'u').replace(/ü/g, 'u')
                    .replace(/Ş/g, 's').replace(/ş/g, 's')
                    .replace(/Ö/g, 'o').replace(/ö/g, 'o')
                    .replace(/Ç/g, 'c').replace(/ç/g, 'c');
            }
            
            // Rakam ve harf karışımı için akıllı karşılaştırma
            function smartCompare(a, b) {
                if (a === '' && b === '') return 0;
                if (a === '') return 1;
                if (b === '') return -1;
                
                // Rakam ve harf karışımını doğru sırala
                var aNorm = normalizeForSort(a);
                var bNorm = normalizeForSort(b);
                
                // Rakam kontrolü
                var aNum = parseFloat(aNorm);
                var bNum = parseFloat(bNorm);
                var aIsNum = !isNaN(aNum) && isFinite(aNum) && aNorm.trim() !== '';
                var bIsNum = !isNaN(bNum) && isFinite(bNum) && bNorm.trim() !== '';
                
                // Her ikisi de rakam ise sayısal karşılaştır
                if (aIsNum && bIsNum) {
                    return aNum - bNum;
                }
                
                // Biri rakam diğeri değilse, rakam önce
                if (aIsNum && !bIsNum) return -1;
                if (!aIsNum && bIsNum) return 1;
                
                // İkisi de metin ise alfabetik karşılaştır
                if (aNorm < bNorm) return -1;
                if (aNorm > bNorm) return 1;
                return 0;
            }
            
            // Sıralama fonksiyonu - Optimize edilmiş
            function sortTable(columnIndex, direction) {
                var rows = Array.from(tbody.querySelectorAll('tr'));
                var sortType = headers[columnIndex].getAttribute('data-sort');
                
                // Önce tüm değerleri hazırla (performans için)
                var rowData = rows.map(function(row) {
                    var cell = row.cells[columnIndex];
                    if (!cell) return { row: row, value: '', text: '' };
                    
                    var text = cell.textContent.trim();
                    
                    // Özel değerler için
                    if (text === '-' || text === '') text = '';
                    
                    // E-posta için özel işlem
                    if (sortType === 'email') {
                        var emailLink = cell.querySelector('a[href^="mailto:"]');
                        if (emailLink) text = emailLink.getAttribute('href').replace('mailto:', '');
                    }
                    
                    // Dahili için emoji'yi temizle
                    if (sortType === 'dahili') {
                        text = text.replace('📞 ', '').trim();
                    }
                    
                    return { row: row, value: text, text: normalizeForSort(text) };
                });
                
                // Sıralama
                rowData.sort(function(a, b) {
                    var result = smartCompare(a.value, b.value);
                    return direction === 'asc' ? result : -result;
                });
                
                // DocumentFragment kullanarak performansı artır
                var fragment = document.createDocumentFragment();
                rowData.forEach(function(item) {
                    fragment.appendChild(item.row);
                });
                
                // Tek seferde ekle
                tbody.appendChild(fragment);
            }
            
            // Başlık tıklama olayları
            headers.forEach(function(header, index) {
                header.addEventListener('click', function() {
                    var columnIndex = index;
                    var direction = 'asc';
                    
                    // Eğer aynı sütuna tekrar tıklandıysa yönü değiştir
                    if (currentSort.column === columnIndex && currentSort.direction === 'asc') {
                        direction = 'desc';
                    }
                    
                    // Tüm başlıklardan sıralama class'larını kaldır
                    headers.forEach(function(h) {
                        h.classList.remove('asc', 'desc');
                    });
                    
                    // Yeni sıralama class'ını ekle
                    header.classList.add(direction);
                    
                    // Sıralamayı yap
                    sortTable(columnIndex, direction);
                    
                    // Mevcut sıralamayı kaydet
                    currentSort.column = columnIndex;
                    currentSort.direction = direction;
                });
            });
        }
    })();
    </script>
    <?php
    return ob_get_clean();
});

// Arama Widget
add_shortcode('kisi_rehberi_arama', function($atts) {
    $atts = shortcode_atts(['placeholder' => 'Kişi ara...'], $atts);
    $nonce = wp_create_nonce('kisi_rehberi_arama');
    return '<div class="kisi-rehberi-arama-embed"><div class="kisi-arama-input-wrapper"><span class="kisi-arama-icon">🔍</span><input type="text" class="kisi-arama-input" data-nonce="'.$nonce.'" placeholder="'.esc_attr($atts['placeholder']).'" autocomplete="off"/><span class="kisi-arama-spinner-embed"></span></div><div class="kisi-arama-sonuclar"></div></div>';
});

// AJAX Arama
add_action('wp_ajax_kisi_rehberi_arama', 'kisi_rehberi_ajax_arama');
add_action('wp_ajax_nopriv_kisi_rehberi_arama', 'kisi_rehberi_ajax_arama');
function kisi_rehberi_ajax_arama() {
    if (!wp_verify_nonce($_POST['nonce'] ?? '', 'kisi_rehberi_arama')) wp_send_json_error();
    
    $q = sanitize_text_field($_POST['arama'] ?? '');
    if (strlen($q) < 2) wp_send_json_success([]);
    
    $users = kisi_rehberi_get_all_users(true);
    $qn = strtr(mb_strtolower($q, 'UTF-8'), ['İ'=>'i','ı'=>'i','Ğ'=>'g','ğ'=>'g','Ü'=>'u','ü'=>'u','Ş'=>'s','ş'=>'s','Ö'=>'o','ö'=>'o','Ç'=>'c','ç'=>'c']);
    
    $results = [];
    foreach ($users as $u) {
        $text = strtr(mb_strtolower($u['display_name'].$u['user_email'].$u['dahili'].$u['departman'].$u['bolum'], 'UTF-8'), ['İ'=>'i','ı'=>'i','Ğ'=>'g','ğ'=>'g','Ü'=>'u','ü'=>'u','Ş'=>'s','ş'=>'s','Ö'=>'o','ö'=>'o','Ç'=>'c','ç'=>'c']);
        if (strpos($text, $qn) !== false) {
            $results[] = $u;
            if (count($results) >= 8) break;
        }
    }
    wp_send_json_success($results);
}

// Embed
add_action('init', function() {
    if (!isset($_GET['kisi_rehberi_embed']) || $_GET['kisi_rehberi_embed'] !== '1') return;
    $users = kisi_rehberi_get_all_users(true);
    $users_json = json_encode(array_map(function($u) {
        return ['n'=>$u['display_name'],'e'=>$u['user_email'],'d'=>$u['dahili'],'dp'=>$u['departman'],'b'=>$u['bolum'],'u'=>$u['unvan'],'g'=>$u['gorev'],'l'=>$u['lokasyon'],'a'=>$u['avatar_url'],'p'=>$u['profile_url']];
    }, $users), JSON_UNESCAPED_UNICODE);
    ?><!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
    <link rel="stylesheet" href="<?php echo KISI_REHBERI_URL; ?>assets/style.css?v=<?php echo KISI_REHBERI_VERSION; ?>">
    </head><body style="margin:0;padding:20px;font-family:'Futura LT W02 Book','Futura',Arial,sans-serif;">
    <div style="margin-bottom:15px;"><div class="kisi-arama-wrapper" id="kisi-arama-wrapper"><input type="text" id="kisi-rehberi-arama" placeholder="🔍 Ara..." style="width:100%;max-width:350px;padding:12px 40px 12px 12px;border:1px solid #e3e7f4;border-radius:6px;"/><span class="kisi-arama-spinner"></span></div></div>
    <table id="kisi-rehberi-table" class="kisi-rehberi-table"><thead><tr><th style="width:55px;"></th><th class="sortable" data-sort="name">Ad Soyad</th><th class="sortable" data-sort="email">E-Posta</th><th class="sortable" data-sort="dahili">Dahili</th><th class="sortable" data-sort="lokasyon">Lokasyon</th><th class="sortable" data-sort="departman">Departman</th><th class="sortable" data-sort="bolum">Bölüm</th><th class="sortable" data-sort="gorev">Görev</th><th class="sortable" data-sort="unvan">Unvan</th></tr></thead><tbody id="kisi-container">
    <?php foreach ($users as $u): ?><tr><td style="padding:6px;"><a href="<?php echo esc_url($u['profile_url']); ?>"><img src="<?php echo esc_url($u['avatar_url']); ?>" class="kisi-avatar"/></a></td><td><a href="<?php echo esc_url($u['profile_url']); ?>" class="kisi-isim-link"><?php echo esc_html($u['display_name']); ?></a></td><td class="kisi-email"><a href="mailto:<?php echo esc_attr($u['user_email']); ?>"><?php echo esc_html(kisi_rehberi_shorten_email($u['user_email'])); ?></a></td><td class="kisi-dahili"><?php echo $u['dahili']?'📞 '.esc_html($u['dahili']):'-'; ?></td><td class="kisi-lokasyon"><?php echo esc_html($u['lokasyon']?:'-'); ?></td><td><?php echo esc_html($u['departman']?:'-'); ?></td><td><?php echo esc_html($u['bolum']?:'-'); ?></td><td><?php echo esc_html($u['unvan']?:'-'); ?></td><td><?php echo esc_html($u['gorev']?:'-'); ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <script>
    (function(){
        var data = <?php echo $users_json; ?>;
        var input = document.getElementById('kisi-rehberi-arama');
        var wrapper = document.getElementById('kisi-arama-wrapper');
        var rows = document.querySelectorAll('#kisi-container tr');
        var timeout;
        function norm(s){if(!s)return'';return s.toLowerCase().replace(/İ/g,'i').replace(/ı/g,'i').replace(/Ğ/g,'g').replace(/ğ/g,'g').replace(/Ü/g,'u').replace(/ü/g,'u').replace(/Ş/g,'s').replace(/ş/g,'s').replace(/Ö/g,'o').replace(/ö/g,'o').replace(/Ç/g,'c').replace(/ç/g,'c');}
        input.addEventListener('input',function(){clearTimeout(timeout);wrapper.classList.add('searching');timeout=setTimeout(function(){var q=norm(input.value);for(var i=0;i<rows.length;i++){var d=data[i];var text=norm(d.n+d.e+d.d+d.dp+d.b+d.u+d.g+d.l);rows[i].style.display=(q===''||text.indexOf(q)!==-1)?'':'none';}wrapper.classList.remove('searching');},100);});
        
        // Tablo sıralama
        var table = document.getElementById('kisi-rehberi-table');
        if (table) {
            var tbody = table.querySelector('tbody');
            var headers = table.querySelectorAll('thead th.sortable');
            var currentSort = { column: null, direction: null };
            
            function normalizeForSort(str) {
                if (!str) return '';
                return String(str).toLowerCase()
                    .replace(/İ/g, 'i').replace(/ı/g, 'i')
                    .replace(/Ğ/g, 'g').replace(/ğ/g, 'g')
                    .replace(/Ü/g, 'u').replace(/ü/g, 'u')
                    .replace(/Ş/g, 's').replace(/ş/g, 's')
                    .replace(/Ö/g, 'o').replace(/ö/g, 'o')
                    .replace(/Ç/g, 'c').replace(/ç/g, 'c');
            }
            
            function smartCompare(a, b) {
                if (a === '' && b === '') return 0;
                if (a === '') return 1;
                if (b === '') return -1;
                
                var aNorm = normalizeForSort(a);
                var bNorm = normalizeForSort(b);
                
                var aNum = parseFloat(aNorm);
                var bNum = parseFloat(bNorm);
                var aIsNum = !isNaN(aNum) && isFinite(aNum) && aNorm.trim() !== '';
                var bIsNum = !isNaN(bNum) && isFinite(bNum) && bNorm.trim() !== '';
                
                if (aIsNum && bIsNum) {
                    return aNum - bNum;
                }
                
                if (aIsNum && !bIsNum) return -1;
                if (!aIsNum && bIsNum) return 1;
                
                if (aNorm < bNorm) return -1;
                if (aNorm > bNorm) return 1;
                return 0;
            }
            
            function sortTable(columnIndex, direction) {
                var rows = Array.from(tbody.querySelectorAll('tr'));
                var sortType = headers[columnIndex].getAttribute('data-sort');
                
                var rowData = rows.map(function(row) {
                    var cell = row.cells[columnIndex];
                    if (!cell) return { row: row, value: '', text: '' };
                    
                    var text = cell.textContent.trim();
                    
                    if (text === '-' || text === '') text = '';
                    
                    if (sortType === 'email') {
                        var emailLink = cell.querySelector('a[href^="mailto:"]');
                        if (emailLink) text = emailLink.getAttribute('href').replace('mailto:', '');
                    }
                    
                    if (sortType === 'dahili') {
                        text = text.replace('📞 ', '').trim();
                    }
                    
                    return { row: row, value: text, text: normalizeForSort(text) };
                });
                
                rowData.sort(function(a, b) {
                    var result = smartCompare(a.value, b.value);
                    return direction === 'asc' ? result : -result;
                });
                
                var fragment = document.createDocumentFragment();
                rowData.forEach(function(item) {
                    fragment.appendChild(item.row);
                });
                
                tbody.appendChild(fragment);
            }
            
            headers.forEach(function(header, index) {
                header.addEventListener('click', function() {
                    var columnIndex = index;
                    var direction = 'asc';
                    
                    if (currentSort.column === columnIndex && currentSort.direction === 'asc') {
                        direction = 'desc';
                    }
                    
                    headers.forEach(function(h) {
                        h.classList.remove('asc', 'desc');
                    });
                    
                    header.classList.add(direction);
                    sortTable(columnIndex, direction);
                    
                    currentSort.column = columnIndex;
                    currentSort.direction = direction;
                });
            });
        }
    })();
    </script>
    </body></html><?php exit;
});

// Frontend Assets
add_action('wp_enqueue_scripts', function() {
    global $post;
    if (!is_a($post, 'WP_Post')) return;
    if (!has_shortcode($post->post_content, 'kisi_rehberi') && !has_shortcode($post->post_content, 'kisi_rehberi_arama')) return;
    
    wp_enqueue_style('kisi-rehberi-style', KISI_REHBERI_URL . 'assets/style.css', [], KISI_REHBERI_VERSION);
    wp_enqueue_script('kisi-rehberi-js', KISI_REHBERI_URL . 'assets/script.js', ['jquery'], KISI_REHBERI_VERSION, true);
    wp_localize_script('kisi-rehberi-js', 'kisiRehberiAjax', ['ajaxurl' => admin_url('admin-ajax.php')]);
});
