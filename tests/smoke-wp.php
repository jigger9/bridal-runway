<?php
/**
 * End-to-end smoke test inside a real WordPress, with the FASHN API mocked.
 * Run on a throwaway install only (it creates users and posts):
 *   W=/path/to/wordpress php tests/smoke-wp.php
 */
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/';
require getenv('W') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$fail = 0;
function ok($name, $cond, $extra = '') { global $fail; echo ($cond ? "ok   " : "FAIL ") . $name . ($cond ? '' : " $extra") . "\n"; if (!$cond) $fail++; }

$r = activate_plugin('bridal-runway/bridal-runway.php');
ok('activate', !is_wp_error($r), is_wp_error($r) ? $r->get_error_message() : '');
// activation hooks ran in this request? run explicitly to be sure tables exist
BR_Jobs::install(); BR_Storage::install();
ok('htaccess', file_exists(BR_Storage::base_dir() . '/.htaccess'));
update_option('br_settings', array('fashn_api_key' => 'test-key'));

// --- mock FASHN ---
$GLOBALS['calls'] = array(); $GLOBALS['mode'] = 'ok';
$jpg = base64_encode(file_get_contents(ABSPATH . 'wp-includes/images/media/default.svg') ?: 'x');
add_filter('pre_http_request', function ($pre, $args, $url) use ($jpg) {
	$GLOBALS['calls'][] = array($args['method'] ?? 'GET', $url, $args['body'] ?? '');
	$json = function ($code, $data, $type = 'application/json') { return array('headers' => array('content-type' => $type), 'body' => is_string($data) ? $data : wp_json_encode($data), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null); };
	if (str_ends_with($url, '/v1/run')) {
		$body = json_decode($args['body'], true);
		if ($GLOBALS['mode'] === 'fail') return $json(400, array('error' => array('message' => 'bad input')));
		return $json(200, array('id' => 'pred-' . $body['model_name'], 'error' => null));
	}
	if (str_contains($url, '/v1/status/')) {
		static $n = array();
		$id = basename($url); $n[$id] = ($n[$id] ?? 0) + 1;
		if ($n[$id] < 2) return $json(200, array('id' => $id, 'status' => 'processing', 'output' => null, 'error' => null));
		if ($id === 'pred-image-to-video') return $json(200, array('id' => $id, 'status' => 'completed', 'output' => array('https://cdn.fashn.ai/x/output_0.mp4'), 'error' => null));
		return $json(200, array('id' => $id, 'status' => 'completed', 'output' => array('data:image/jpeg;base64,' . base64_encode('JPEGDATA-' . $id)), 'error' => null));
	}
	if ($url === 'https://cdn.fashn.ai/x/output_0.mp4') return $json(200, 'MP4DATA', 'video/mp4');
	return $json(404, array('error' => 'unexpected ' . $url));
}, 10, 3);
$GLOBALS['mails'] = array();
add_filter('pre_wp_mail', function ($null, $atts) { $GLOBALS['mails'][] = $atts; return true; }, 10, 2);

// --- fixtures ---
$uid = wp_insert_user(array('user_login' => 'bride-' . wp_generate_password(6, false), 'user_pass' => 'x', 'user_email' => wp_generate_password(8, false) . '@example.com'));
$up = wp_upload_dir(); file_put_contents($up['basedir'] . '/dress.jpg', 'DRESSJPEG');
$pid = wp_insert_post(array('post_title' => 'Νυφικό Α', 'post_status' => 'publish', 'post_type' => 'post'));
$att = wp_insert_attachment(array('post_mime_type' => 'image/jpeg', 'post_title' => 'dress', 'post_status' => 'inherit'), $up['basedir'] . '/dress.jpg', $pid);
set_post_thumbnail($pid, $att); update_post_meta($pid, '_br_enabled', 'yes'); update_post_meta($pid, '_br_ai_hint', 'asymmetric one-shoulder neckline');
$pid2 = wp_insert_post(array('post_title' => 'Νυφικό Β', 'post_status' => 'publish', 'post_type' => 'post'));
set_post_thumbnail($pid2, $att); update_post_meta($pid2, '_br_enabled', 'yes');

wp_set_current_user($uid);

// REST validation (before any upload)
$req = new WP_REST_Request('POST', '/bridal-runway/v1/runs'); $req->set_param('product_id', $pid);
$res = rest_do_request($req);
ok('consent required', $res->get_status() === 400 && $res->get_data()['code'] === 'consent_required', wp_json_encode($res->get_data()));
$req->set_param('consent', '1'); $req->set_param('adult', '1');
$res = rest_do_request($req);
ok('measurements required for new bride', $res->get_data()['code'] === 'bad_measurements', wp_json_encode($res->get_data()));
$req->set_param('measurements', array('height' => 165, 'bust' => 86, 'waist' => 70, 'hips' => 102));
$res = rest_do_request($req);
ok('face required', $res->get_data()['code'] === 'face_required', wp_json_encode($res->get_data()));
$req2 = new WP_REST_Request('POST', '/bridal-runway/v1/runs'); $req2->set_param('product_id', 999);
$req2->set_param('consent','1'); $req2->set_param('adult','1');
ok('disabled product rejected', rest_do_request($req2)->get_data()['code'] === 'product_not_enabled');

// Profile as if photos were uploaded
$face = BR_Storage::save_bytes($uid, 'FACEJPEG', 'face', 'jpg');
BR_Jobs::replace_profile($uid, array('height' => 165, 'bust' => 86, 'waist' => 70, 'hips' => 102), array($face), null);

// Steps the pipeline as the scheduler would, with the poll delay already passed each time.
function step_run(int $id): void { global $wpdb; $wpdb->update(BR_Jobs::table(), array('updated_at' => '2000-01-01 00:00:00'), array('id' => $id)); BR_Pipeline::advance($id); }

// Run 1: full pipeline
$run = BR_Jobs::create($uid, $pid, 'fashn', false);
for ($i = 0; $i < 20; $i++) { step_run($run); $r = BR_Jobs::get($run); if (in_array($r['status'], array('done','failed'))) break; }
$r = BR_Jobs::get($run);
ok('run1 done', $r['status'] === 'done', wp_json_encode($r));
ok('run1 video stored', $r['video_file'] && file_get_contents(BR_Storage::abs_path($r['video_file'])) === 'MP4DATA');
ok('run1 tryon stored', $r['tryon_file'] && file_get_contents(BR_Storage::abs_path($r['tryon_file'])) === 'JPEGDATA-pred-tryon-max');
$prof = BR_Jobs::get_profile($uid);
ok('body saved to profile', !empty($prof['body_file']) && BR_Storage::abs_path($prof['body_file']));
$bodyCall = array_values(array_filter($GLOBALS['calls'], fn($c) => str_contains($c[2], 'model-create')))[0] ?? null;
$bodyIn = json_decode($bodyCall[2], true)['inputs'] ?? array();
ok('body prompt uses size 42 + pear', str_contains($bodyIn['prompt'] ?? '', 'EU dress size 42') && str_contains($bodyIn['prompt'], 'pear'), $bodyIn['prompt'] ?? '');
ok('face sent as base64', str_starts_with($bodyIn['face_reference'] ?? '', 'data:image/jpeg;base64,'));
$tryCall = array_values(array_filter($GLOBALS['calls'], fn($c) => str_contains($c[2], 'tryon-max')))[0] ?? null;
ok('dress hint sent to tryon-max', str_contains(json_decode($tryCall[2], true)['inputs']['prompt'] ?? '', 'asymmetric one-shoulder neckline'));
ok('dress sent', str_contains(base64_decode(explode(',', json_decode($tryCall[2], true)['inputs']['product_image'])[1]), 'DRESSJPEG'));
ok('email sent', count($GLOBALS['mails']) === 1 && $GLOBALS['mails'][0]['to'] === get_userdata($uid)->user_email);

// REST status with signed URLs
$res = rest_do_request(new WP_REST_Request('GET', '/bridal-runway/v1/runs/' . $run));
$d = $res->get_data();
ok('status payload', $d['status'] === 'done' && str_contains($d['video'], 'sig='), wp_json_encode($d));
parse_str(parse_url($d['video'], PHP_URL_QUERY), $q);
ok('signature valid', BR_Storage::verify(rawurldecode($q['f']), (int) $q['exp'], $q['sig']));
ok('tampered signature rejected', !BR_Storage::verify(rawurldecode($q['f']), (int) $q['exp'] + 1, $q['sig']));

// Another user cannot read the run
$other = wp_insert_user(array('user_login' => 'other-' . wp_generate_password(6, false), 'user_pass' => 'x', 'user_email' => wp_generate_password(8, false) . '@example.com'));
wp_set_current_user($other);
ok('other user 404', rest_do_request(new WP_REST_Request('GET', '/bridal-runway/v1/runs/' . $run))->get_status() === 404);
wp_set_current_user($uid);

// Run 2: second dress skips body
$before = count(array_filter($GLOBALS['calls'], fn($c) => str_contains($c[2], 'model-create')));
$run2 = BR_Jobs::create($uid, $pid2, 'fashn', true);
for ($i = 0; $i < 20; $i++) { step_run($run2); $r2 = BR_Jobs::get($run2); if (in_array($r2['status'], array('done','failed'))) break; }
$after = count(array_filter($GLOBALS['calls'], fn($c) => str_contains($c[2], 'model-create')));
ok('run2 done without new body', $r2['status'] === 'done' && $before === $after, wp_json_encode($r2));

// Limits via /me
$me = rest_do_request(new WP_REST_Request('GET', '/bridal-runway/v1/me'))->get_data();
ok('remaining = 1', $me['remaining'] === 1, wp_json_encode($me));
ok('profile size 42', ($me['profile']['size'] ?? null) === 42);

// Failure path does not count
$GLOBALS['mode'] = 'fail';
$run3 = BR_Jobs::create($uid, $pid, 'fashn', true);
step_run($run3);
ok('run3 failed', BR_Jobs::get($run3)['status'] === 'failed');
ok('failed run not counted', BR_Jobs::count_for_user($uid) === 2);
$GLOBALS['mode'] = 'ok';

// Limit reached
update_option('br_settings', array('fashn_api_key' => 'test-key', 'free_runs_per_user' => 2));
$res = rest_do_request($req);
ok('limit reached', $res->get_data()['code'] === 'limit_reached', wp_json_encode($res->get_data()));
update_user_meta($uid, 'br_extra_runs', 1);
$res = rest_do_request($req);
ok('extra runs lift limit', ($res->get_data()['code'] ?? '') !== 'limit_reached', wp_json_encode($res->get_data()));

// Purge after retention
global $wpdb;
$wpdb->update(BR_Jobs::table(), array('created_at' => gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS)), array('id' => $run));
$vid = BR_Jobs::get($run)['video_file'];
BR_Jobs::purge_expired();
ok('old run purged', BR_Jobs::get($run)['purged'] == 1 && !BR_Storage::abs_path($vid));
ok('recent run kept', BR_Jobs::get($run2)['purged'] == 0 && BR_Storage::abs_path(BR_Jobs::get($run2)['video_file']));

// Delete my data
$res = rest_do_request(new WP_REST_Request('DELETE', '/bridal-runway/v1/me'));
ok('delete me', $res->get_data()['deleted'] === true);
ok('files gone', !is_dir(BR_Storage::base_dir() . '/' . $uid));
ok('profile gone', BR_Jobs::get_profile($uid) === array());
ok('runs purged', BR_Jobs::get($run2)['purged'] == 1 && BR_Jobs::get($run2)['video_file'] === null);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
