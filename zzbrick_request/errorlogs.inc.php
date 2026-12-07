<?php

/**
 * default module
 * show overview of error logs
 *
 * Part of »Zugzwang Project«
 * https://www.zugzwang.org/modules/default
 *
 * @author Gustaf Mossakowski <gustaf@koenige.org>
 * @copyright Copyright © 2021-2026 Gustaf Mossakowski
 * @license http://opensource.org/licenses/lgpl-3.0.html LGPL-3.0
 *
 * Variables
 * translate_pot = admin
 */


/**
 * show settings for error and further logging
 *
 * @return array
 */
function mod_default_errorlogs() {
	wrap_include('log', 'default');

	if (wrap_setting('error_handling')) {
		$data['error_handling_'.wrap_setting('error_handling')] = true;
	}
	$data['error_mail_level'] = implode(', ', wrap_setting('error_mail_level'));
	
	if (wrap_setting('log_errors')) {
		$data['logfiles'] = mf_default_log_files();
		$data['logfiles'] = array_values($data['logfiles']);
		foreach ($data['logfiles'] as $index => $logfile) {
			$data['logfiles'][$index]['title'] = implode(', ', $logfile['title']);
			$data['logfiles'][$index]['filesize'] = filesize($logfile['path']);
			if (str_starts_with($logfile['path'], wrap_setting('cms_dir')))
				$data['logfiles'][$index]['inside_log_dir'] = true;
			if (count($data['logfiles'][$index]['types']) === 1)
				$data['logfiles'][$index]['types'] = false;
		}
	}

	if (wrap_setting('log_mail')) {
		$files = array_merge(
			glob(wrap_setting('log_dir').'/mail.log') ?: [],
			glob(wrap_setting('log_dir').'/mail/*.log') ?: []
		);
		$data['mail_log_filesize'] = array_sum(array_map('filesize', $files));
	}
	if (wrap_setting('zzform_upload_log')) {
		$data['upload_log_filesize'] = file_exists(wrap_setting('log_dir').'/zzform/upload.log')
			? filesize(wrap_setting('log_dir').'/zzform/upload.log') : 0;		
	}

	$page['text'] = wrap_template('errorlogs', $data);
	return $page;
}
