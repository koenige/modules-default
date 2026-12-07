<?php 

/**
 * default module
 * output of mail log
 *
 * Part of »Zugzwang Project«
 * https://www.zugzwang.org/modules/default
 *
 * @author Gustaf Mossakowski <gustaf@koenige.org>
 * @copyright Copyright © 2020-2026 Gustaf Mossakowski
 * @license http://opensource.org/licenses/lgpl-3.0.html LGPL-3.0
 *
 * Variables
 * translate_pot = admin
 */


/**
 * output of mail log
 *
 * @param array $params
 * @return array $page
 */
function mod_default_make_maillog($params) {
	$page['title'] = wrap_text('Mail Log');
	$page['breadcrumbs'][]['title'] = wrap_text('Mail Log');
	$page['query_strings'] = ['limit', 'mail_sent', 'q', 'scope', 'deleteall'];
	$page['extra']['css'][] = 'default/maintenance.css';
	$logfile = wrap_setting('log_dir').'/mail.log';
	if (!file_exists($logfile)) {
		$data = [
			'logfile' => $logfile,
			'logfile_inexistent' => true
		];
		$page['text'] = wrap_template('maillog', $data);
		return $page;
	}

	zzform_list_init();
	wrap_include('file', 'zzwrap');
	$data = [];
	$data['message'] = '';
	if (!empty($_GET['mail_sent']))
		$data['message'] = wrap_text('The mail was sent again.');

	$index = mod_default_make_maillog_index($logfile);
	if (isset($_POST['resend']) AND $_POST['resend'] !== '') {
		$data['message'] = mod_default_make_maillog_resend($logfile, $index, $_POST['resend']);
	} elseif (!empty($_POST['mail'])) {
		$data['message'] = mod_default_make_maillog_delete($logfile, $index, array_keys($_POST['mail']));
		$index = mod_default_make_maillog_index($logfile);
	}

	list($data['deleteall_url'], $data['deleteall_filter']) = mf_default_delete_all_form();
	if ($data['deleteall_url']) {
		$page['text'] = wrap_template('maillog', $data);
		return $page;
	}

	if (!empty($_POST['deleteall'])) {
		$data['message'] = mod_default_make_maillog_delete_all($logfile, $index);
		// show remaining mails without search filter
		unset($_GET['q'], $_GET['scope']);
		zzform_url_remove(['q', 'scope']);
		wrap_setting('request_uri', zzform_url('full+qs_zzform'));
		$index = mod_default_make_maillog_index($logfile);
	}

	// newest mails first
	$found = array_reverse($index['found']);
	$data['total_rows'] = count($found);
	if (!empty($_GET['limit']) AND $_GET['limit'] === 'last')
		wrap_page_limit('last', $data['total_rows']);
	if (wrap_page_limit())
		$found = array_slice($found, wrap_page_limit('start'), wrap_setting('zzform_limit'));

	$data['mails'] = [];
	$handle = fopen($logfile, 'rb');
	foreach ($found as $mail_no) {
		$mail = mod_default_make_maillog_read($handle, $index['mails'][$mail_no]);
		$data['mails'][] = mod_default_make_maillog_display($mail, $mail_no);
	}
	fclose($handle);

	$data['total_records'] = zz_list_total_records($data['total_rows']);
	$data['pages'] = zz_list_pages($data['total_rows']);
	wrap_setting('zzform_search_form_always', true);
	$searchform = zz_search_form(mod_default_make_maillog_search_fields(), '', $data['total_rows'], $data['total_rows']);
	$data['searchform'] = $searchform['bottom'];

	$page['text'] = wrap_template('maillog', $data);
	$page['text'] .= wrap_template('zzform-foot');
	return $page;
}

/**
 * get positions of all mails in log file, reading it once line by line
 *
 * @param string $logfile
 * @return array
 *		array mails: per mail no. list of first byte, length in bytes
 *		array found: mail nos. matching search
 */
function mod_default_make_maillog_index($logfile) {
	$separator = trim(wrap_mail_separator());
	$index = [
		'mails' => [],
		'found' => []
	];
	$handle = fopen($logfile, 'rb');
	$start = NULL;
	$mail_closed = false;
	$raw = '';
	while (true) {
		$position = ftell($handle);
		$line = fgets($handle);
		if ($line === false) break;
		$trimmed = trim($line);
		if ($trimmed !== '' AND (!isset($start) OR $mail_closed)) {
			// start of a new mail
			if (isset($start))
				mod_default_make_maillog_index_add($index, $start, $position, $raw);
			$start = $position;
			$mail_closed = false;
			$raw = '';
		}
		if (isset($start) AND !empty($_GET['q'])) $raw .= $line;
		if ($trimmed === $separator) $mail_closed = true;
	}
	if (isset($start))
		mod_default_make_maillog_index_add($index, $start, ftell($handle), $raw);
	fclose($handle);
	return $index;
}

/**
 * add a mail to index, check if it matches search
 *
 * @param array $index
 * @param int $start first byte
 * @param int $end first byte after mail
 * @param string $raw mail content, only if searched
 * @return void
 */
function mod_default_make_maillog_index_add(&$index, $start, $end, $raw) {
	$mail_no = count($index['mails']);
	$index['mails'][$mail_no] = [$start, $end - $start];
	if (!empty($_GET['q'])) {
		$mail = mod_default_make_maillog_parse($raw);
		if (!mod_default_make_maillog_searched($mail)) return;
	}
	$index['found'][] = $mail_no;
}

/**
 * check if a mail matches search query, regarding scope
 *
 * @param array $mail
 * @return bool
 */
function mod_default_make_maillog_searched($mail) {
	$scope = $_GET['scope'] ?? '';
	$fields = mod_default_make_maillog_search_fields();
	if (array_key_exists($scope, $fields))
		return mf_default_searched($mail['headers'][$fields[$scope]['header']] ?? '');

	foreach ($mail['headers'] as $value) {
		if (mf_default_searched($value)) return true;
	}
	return mf_default_searched($mail['message']);
}

/**
 * fields for scope of search form
 *
 * @return array
 */
function mod_default_make_maillog_search_fields() {
	$fields = [];
	foreach (['From', 'To', 'Subject'] as $header) {
		$scope = strtolower($header);
		$fields[$scope] = [
			'title' => wrap_text($header),
			'type' => 'text',
			'display_field' => $scope,
			'header' => $header
		];
	}
	return $fields;
}

/**
 * prepare a mail for output in list
 *
 * @param array $mail
 * @param int $mail_no
 * @return array
 */
function mod_default_make_maillog_display($mail, $mail_no) {
	$date = $mail['headers']['Date'] ?? '';
	if ($date) $date = substr(wrap_date($date, 'rfc1123->datetime'), 0, 16);
	return [
		'no' => $mail_no,
		'hash' => $mail['hash'],
		'date' => $date,
		'from' => mod_default_make_maillog_html($mail['headers']['From'] ?? '', 'from'),
		'to' => mod_default_make_maillog_html($mail['headers']['To'] ?? '', 'to'),
		'subject' => mod_default_make_maillog_html($mail['headers']['Subject'] ?? '', 'subject'),
		'message' => mod_default_make_maillog_html($mail['message'], 'message')
	];
}

/**
 * escape value for HTML output, mark search string
 *
 * @param string $value
 * @param string $field
 * @return string
 */
function mod_default_make_maillog_html($value, $field) {
	$value = wrap_html_escape($value);
	$value = zz_mark_search_string($value, $field);
	return str_replace('%%%', '%\%\%', $value);
}

/**
 * send a mail from log again
 *
 * @param string $logfile
 * @param array $index
 * @param string $mail_no
 * @return string message, redirect if mail was sent
 */
function mod_default_make_maillog_resend($logfile, $index, $mail_no) {
	$maildata = mod_default_make_maillog_verified($logfile, $index, [$mail_no]);
	if (!$maildata) return wrap_text('Mail was not sent.');
	$maildata = reset($maildata);

	$mail = [];
	$mail['to'] = $maildata['headers']['To'] ?? '';
	$mail['subject'] = $maildata['headers']['Subject'] ?? '';
	$mail['message'] = $maildata['message'];
	foreach ($maildata['headers'] as $key => $value) {
		if (in_array($key, ['To', 'Subject'])) continue;
		$mail['headers'][$key] = $value;
	}
	// no signature, no prefix, was already added
	wrap_setting('mail_with_signature', false);
	wrap_setting('mail_subject_prefix', '');
	$success = wrap_mail($mail);
	if (!$success) return wrap_text('Mail was not sent.');
	wrap_redirect_change(wrap_setting('request_uri').'&mail_sent=1');
}

/**
 * delete selected mails from log
 *
 * @param string $logfile
 * @param array $index
 * @param array $mail_nos
 * @return string
 */
function mod_default_make_maillog_delete($logfile, $index, $mail_nos) {
	$mails = mod_default_make_maillog_verified($logfile, $index, $mail_nos);
	return mod_default_make_maillog_delete_bytes($logfile, $index, array_keys($mails));
}

/**
 * get mails from log whose content did not change since the form was shown
 *
 * @param string $logfile
 * @param array $index
 * @param array $mail_nos
 * @return array
 */
function mod_default_make_maillog_verified($logfile, $index, $mail_nos) {
	$mails = [];
	$handle = fopen($logfile, 'rb');
	foreach ($mail_nos as $mail_no) {
		$mail_no = intval($mail_no);
		if (empty($index['mails'][$mail_no])) continue;
		if (empty($_POST['hash'][$mail_no])) continue;
		$mail = mod_default_make_maillog_read($handle, $index['mails'][$mail_no]);
		if ($mail['hash'] !== $_POST['hash'][$mail_no]) continue;
		$mails[$mail_no] = $mail;
	}
	fclose($handle);
	return $mails;
}

/**
 * delete all mails matching search, or empty log if there is no search
 *
 * @param string $logfile
 * @param array $index
 * @return string
 */
function mod_default_make_maillog_delete_all($logfile, $index) {
	if (!empty($_GET['q']))
		return mod_default_make_maillog_delete_bytes($logfile, $index, $index['found']);

	if (!is_writable($logfile))
		return wrap_text('File %s is not writable.', ['values' => $logfile]);
	$handle = fopen($logfile, 'r+');
	flock($handle, LOCK_EX);
	ftruncate($handle, 0);
	flock($handle, LOCK_UN);
	fclose($handle);
	return wrap_text('%d mails deleted.', ['values' => count($index['mails'])]);
}

/**
 * delete mails from log by their byte ranges
 *
 * @param string $logfile
 * @param array $index
 * @param array $mail_nos
 * @return string
 */
function mod_default_make_maillog_delete_bytes($logfile, $index, $mail_nos) {
	$ranges = [];
	foreach ($mail_nos as $mail_no)
		$ranges[] = $index['mails'][$mail_no];
	$error = wrap_file_delete_bytes($logfile, $ranges);
	if ($error) return $error;
	return wrap_text('%d mails deleted.', ['values' => count($ranges)]);
}

/**
 * read a single mail from log file
 *
 * @param resource $handle
 * @param array $position first byte, length in bytes
 * @return array
 */
function mod_default_make_maillog_read($handle, $position) {
	$raw = stream_get_contents($handle, $position[1], $position[0]);
	$mail = mod_default_make_maillog_parse($raw);
	$mail['hash'] = sha1($raw);
	return $mail;
}

/**
 * split a mail from log file into headers and message
 *
 * @param string $raw
 * @return array
 */
function mod_default_make_maillog_parse($raw) {
	$separator = trim(wrap_mail_separator());
	$mail = [
		'headers' => [],
		'message' => ''
	];
	$message = [];
	$in_head = true;
	$header = '';
	foreach (explode("\n", $raw) as $line) {
		$line = rtrim($line);
		if (!$in_head) {
			if ($line !== $separator) $message[] = $line;
			continue;
		}
		if ($line === '') {
			$in_head = false;
			continue;
		}
		if ($header AND in_array(substr($line, 0, 1), [' ', "\t"])) {
			// folded header
			$mail['headers'][$header] .= ' '.trim($line);
			continue;
		}
		$colon = strpos($line, ':');
		if (!$colon) {
			$in_head = false;
			$message[] = $line;
			continue;
		}
		$header = substr($line, 0, $colon);
		$mail['headers'][$header] = trim(substr($line, $colon + 1));
	}
	$mail['message'] = trim(implode("\n", $message), "\n");
	return $mail;
}
