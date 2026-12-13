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
	$page['query_strings'] = ['limit', 'mail_sent', 'q', 'scope', 'deleteall', 'year'];
	$page['extra']['css'][] = 'default/maintenance.css';
	zzform_list_init();
	wrap_include('file', 'zzwrap');
	$data = [];
	$data['message'] = '';

	$legacy = wrap_setting('log_dir').'/mail.log';
	if (!empty($_POST['split']) AND file_exists($legacy))
		list($data['split_message'], $data['split_years']) = mod_default_make_maillog_split($legacy);
	$data['legacy'] = file_exists($legacy);
	if ($data['legacy'])
		$data['legacy_size'] = filesize($legacy);

	$years = mod_default_make_maillog_years();
	$year = $_GET['year'] ?? '';
	if (!in_array($year, $years, true)) $year = date('Y');
	foreach ($years as $value)
		$data['years'][] = ['year' => $value, 'current' => $value === $year];

	$logfile = wrap_mail_log_file($year);
	if (!file_exists($logfile)) {
		$data['logfile'] = $logfile;
		$data['logfile_inexistent'] = true;
		$page['text'] = wrap_template('maillog', $data);
		return $page;
	}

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
 * years with a mail log file, "unknown" last
 *
 * @return array
 */
function mod_default_make_maillog_years() {
	$years = [];
	foreach (glob(dirname(wrap_mail_log_file()).'/*.log') ?: [] as $file) {
		$year = basename($file, '.log');
		if (wrap_mail_log_file($year)) $years[] = $year;
	}
	sort($years);
	return $years;
}

/**
 * split mail.log into one file per year
 *
 * run after new mail goes to the year files, so nothing appends to mail.log
 * @param string $legacy path of mail.log
 * @return array message, list of years with mails, bytes
 */
function mod_default_make_maillog_split($legacy) {
	set_time_limit(0);
	ignore_user_abort(true);
	$free = disk_free_space(dirname($legacy));
	if ($free !== false AND $free < filesize($legacy))
		return [wrap_text('Not enough free disk space to split the mail log.'), []];

	$dir = dirname(wrap_mail_log_file());
	wrap_mkdir($dir);
	list($error, $years) = mod_default_make_maillog_split_copy($legacy, $dir);
	ksort($years);
	$years = array_values($years);
	if ($error) return [$error, $years];

	$current = date('Y');
	foreach ($years as $stat) {
		if ($stat['year'] === $current) continue;
		$target = wrap_mail_log_file($stat['year']);
		if (!rename($dir.'/'.$stat['year'].'.log.splitting', $target))
			return [wrap_text('Cannot write %s.', ['values' => $target]), $years];
	}
	$pending = $dir.'/'.$current.'.log.splitting';
	if (file_exists($pending) AND !mod_default_make_maillog_split_join($pending, wrap_mail_log_file()))
		return [wrap_text('Cannot write %s.', ['values' => wrap_mail_log_file()]), $years];
	if (!unlink($legacy))
		return [wrap_text('Cannot write %s.', ['values' => $legacy]), $years];
	return [wrap_text('Mail log split by year.'), $years];
}

/**
 * copy each mail from the old log to a .log.splitting file for its year
 *
 * @param string $legacy
 * @param string $dir
 * @return array error message, per year: year, mails, bytes
 */
function mod_default_make_maillog_split_copy($legacy, $dir) {
	$source = fopen($legacy, 'rb');
	if (!$source)
		return [wrap_text('Cannot open %s for reading.', ['values' => $legacy]), []];

	$separator = trim(wrap_mail_separator());
	$handles = [];
	$years = [];
	$error = '';
	$mail = '';
	$date = '';
	$have_mail = false;
	$mail_closed = false;
	while (($line = fgets($source)) !== false) {
		$trimmed = trim($line);
		if ($trimmed !== '' AND (!$have_mail OR $mail_closed)) {
			// start of a new mail
			if ($have_mail) {
				$error = mod_default_make_maillog_split_write($handles, $years, $dir, $date, $mail);
				if ($error) break;
				$mail = '';
			}
			$have_mail = true;
			$mail_closed = false;
			$date = '';
		}
		$mail .= $line;
		if ($date === '' AND str_starts_with($trimmed, 'Date:'))
			$date = trim(substr($trimmed, 5));
		if ($trimmed === $separator) $mail_closed = true;
	}
	if ($have_mail AND !$error)
		$error = mod_default_make_maillog_split_write($handles, $years, $dir, $date, $mail);
	fclose($source);
	foreach ($handles as $handle) fclose($handle);
	return [$error, $years];
}

/**
 * append one mail to the .log.splitting file for its year
 *
 * @param array $handles open files per year
 * @param array $years per year: year, mails, bytes
 * @param string $dir
 * @param string $date Date header, year in server timezone
 * @param string $mail
 * @return string error message, empty on success
 */
function mod_default_make_maillog_split_write(&$handles, &$years, $dir, $date, $mail) {
	$time = $date ? strtotime($date) : false;
	$year = $time ? date('Y', $time) : 'unknown';
	$path = $dir.'/'.$year.'.log.splitting';
	if (!isset($handles[$year])) {
		$handle = fopen($path, 'wb');
		if (!$handle) return wrap_text('Cannot write %s.', ['values' => $path]);
		$handles[$year] = $handle;
		$years[$year] = ['year' => $year, 'mails' => 0, 'bytes' => 0];
	}
	if (fwrite($handles[$year], $mail) !== strlen($mail))
		return wrap_text('Cannot write %s.', ['values' => $path]);
	$years[$year]['mails']++;
	$years[$year]['bytes'] += strlen($mail);
	return '';
}

/**
 * put the old mails of the current year in front of mail logged since the change
 *
 * rewrites the same locked file, so an append waiting on LOCK_EX lands at the end
 * @param string $pending old mails of the current year
 * @param string $yearfile
 * @return bool
 */
function mod_default_make_maillog_split_join($pending, $yearfile) {
	$handle = fopen($yearfile, 'c+b');
	if (!$handle) return false;
	if (!flock($handle, LOCK_EX)) {
		fclose($handle);
		return false;
	}
	$recent = stream_get_contents($handle);
	$source = fopen($pending, 'rb');
	$success = false;
	if ($recent !== false AND $source) {
		rewind($handle);
		$copied = stream_copy_to_stream($source, $handle);
		$success = ($copied === filesize($pending)
			AND fwrite($handle, $recent) === strlen($recent)
			AND ftruncate($handle, $copied + strlen($recent))
			AND fflush($handle));
	}
	if ($source) fclose($source);
	flock($handle, LOCK_UN);
	fclose($handle);
	if ($success) unlink($pending);
	return $success;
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

	// Date header is RFC1123 in GMT; match a prefix of the local date the list shows
	$date = mod_default_make_maillog_datetime($mail['headers']['Date'] ?? '');
	$query = mod_default_make_maillog_date_query();
	if ($query AND str_starts_with($date, $query)) return true;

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
	$date = mod_default_make_maillog_datetime($mail['headers']['Date'] ?? '');
	return [
		'no' => $mail_no,
		'hash' => $mail['hash'],
		'date' => mod_default_make_maillog_date_html($date),
		'from' => mod_default_make_maillog_html($mail['headers']['From'] ?? '', 'from'),
		'to' => mod_default_make_maillog_html($mail['headers']['To'] ?? '', 'to'),
		'subject' => mod_default_make_maillog_html($mail['headers']['Subject'] ?? '', 'subject'),
		'message' => mod_default_make_maillog_html($mail['message'], 'message')
	];
}

/**
 * local datetime for the list, search prefix marked
 *
 * The list shows minutes. A query with seconds, or with T instead of a space,
 * still marks the visible part that matched.
 *
 * @param string $datetime YYYY-MM-DD HH:ii:ss
 * @return string
 */
function mod_default_make_maillog_date_html($datetime) {
	$shown = $datetime ? substr($datetime, 0, 16) : '';
	if (!empty($_GET['export'])) return $shown;

	$query = mod_default_make_maillog_date_query();
	if (!$query) return zz_mark_search_string($shown, 'date');
	if (!str_starts_with($datetime, $query)) return zz_mark_search_string($shown, 'date');

	$length = strlen($query);
	if ($length > strlen($shown)) $length = strlen($shown);
	$marked = substr($shown, 0, $length);
	$rest = substr($shown, $length);
	return '<span class="highlight">'.$marked.'</span>'.$rest;
}

/**
 * Date header as local YYYY-MM-DD HH:ii:ss
 *
 * @param string $date RFC1123 date
 * @return string
 */
function mod_default_make_maillog_datetime($date) {
	if (!$date) return '';
	if (strtotime($date) === false) return '';
	return wrap_date($date, 'rfc1123->datetime');
}

/**
 * search query when it is a prefix of the local datetime
 *
 * Year, month, day, hour, minute or second, each component complete.
 * T between date and time is treated as a space.
 *
 * @return string normalized query, or empty
 */
function mod_default_make_maillog_date_query() {
	if (empty($_GET['q'])) return '';
	$scope = $_GET['scope'] ?? '';
	if (array_key_exists($scope, mod_default_make_maillog_search_fields())) return '';

	$query = trim($_GET['q']);
	$query = str_replace('T', ' ', $query);
	if (!preg_match('/^\d{4}(?:-\d{2}(?:-\d{2}(?: \d{2}(?::\d{2}(?::\d{2})?)?)?)?)?$/', $query))
		return '';
	return $query;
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
