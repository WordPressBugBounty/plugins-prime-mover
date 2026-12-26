<?php
namespace Codexonics\PrimeMoverFramework\utilities;

/*
 * This file is part of the Codexonics.PrimeMoverFramework package.
 *
 * (c) Codexonics Ltd
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Codexonics\PrimeMoverFramework\classes\PrimeMoverSystemChecks;
use Codexonics\PrimeMoverFramework\classes\PrimeMoverProgressHandlers;
use Codexonics\PrimeMoverBridgeIO;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Prime Mover Upload Utilities
 * Helper functionality for Uploads
 *
 */
class PrimeMoverUploadUtilities
{
    private $system_checks;
    private $chunk;
    private $progress_handlers;
    
    /**
     *
     * Constructor
     */
    public function __construct(
        PrimeMoverSystemChecks $system_checks,
        PrimeMoverProgressHandlers $progress_handlers
    ) 
    {
        $this->system_checks = $system_checks;
        $this->chunk = 0;
        $this->progress_handlers = $progress_handlers;        
    }
    
    /**
     * Get progress handlers
     * @return \Codexonics\PrimeMoverFramework\classes\PrimeMoverProgressHandlers
     */
    public function getProgressHandlers()
    {
        return $this->progress_handlers;
    }
    
    /**
     * Init hooks
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itAddsInitHooks()
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksIfHooksAreOutdated()
     */
    public function initHooks() 
    {
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setRetryLimit'], 10, 1 );
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setUploadErrorAnalysis'], 15, 1 );
        
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setRestoreAsDone'], 20, 1 );
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setRestoreImageAsDone'], 25, 1 );
        
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setUploadError'], 30, 1 );
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setUploadRefreshInterval'], 40, 1 );
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setMinutesText'], 50, 1 );
        
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setIfLocal'], 60, 1 );
        add_filter( 'prime_mover_ajax_rendered_js_object', [$this, 'setBrowserUploadSizeLimit'], 70, 1 );
        
        add_action('prime_mover_maintenance_cron_tasks', [$this, 'readPartFilesAndDelete']);
        add_filter('prime_mover_do_process_thirdparty_data', [$this, 'maybeCleanUpUploadsImportOnSuccess'], 0, 3);
    }

    /**
     * Maybe clean up uploads import directory on import success
     * @param array $ret
     * @param number $blogid_to_import
     * @param number $start_time
     * @return string
     */
    public function maybeCleanUpUploadsImportOnSuccess($ret = [], $blogid_to_import = 0, $start_time = 0)
    {
        if (!$this->getSystemAuthorization()->isUserAuthorized()) {
            $ret['error'] = esc_html__('Unauthorized', 'prime-mover');
            return $ret;
        }

        if (!empty($ret['3rdparty_current_function']) && __FUNCTION__ !== $ret['3rdparty_current_function']) {
            return $ret;
        }

        $ret['3rdparty_current_function'] = __FUNCTION__;
        $last_processor = apply_filters('prime_mover_is_thirdparty_lastprocessor', false, $this, __FUNCTION__, $ret, $blogid_to_import);
        
        if (!isset($ret['file']) || !isset($ret['wprime_tar_config_set']['tar_root_folder'])) {
            return $this->cleanupBailOut($ret, $last_processor);
        }
        
        $filename = $ret['file'];
        $tar_root = $ret['wprime_tar_config_set']['tar_root_folder'];
        
        if (!is_string($filename) || !is_string($tar_root)) {
            return $this->cleanupBailOut($ret, $last_processor);
        }

        $filename = trim($filename);
        $tar_root = trim($tar_root);

        if (empty($filename) || empty($tar_root)) {
            return $this->cleanupBailOut($ret, $last_processor);
        }

        $user_id = $this->getSystemInitialization()->getCurrentUserId();
        $downloaded_info = get_user_meta($user_id, hash('adler32', $this->getFileNameforHashing($filename)), true);      
        
        $canonical_filename = $this->getCanonicalFile($filename, $tar_root, $downloaded_info);
        if (!$canonical_filename) {
            return $this->cleanupBailOut($ret, $last_processor);
        }
        
        $import_upload_dir = $this->getSystemInitialization()->getDefaultImportFolder();
        $assembled_path = trailingslashit(wp_normalize_path($import_upload_dir)) . $canonical_filename;
        if (!$this->verifyPackagePaths($assembled_path, $import_upload_dir)) {
            return $this->cleanupBailOut($ret, $last_processor);
        }

        $target_file = wp_basename($assembled_path);
        $ret = $this->readPartFilesAndDelete($ret, $target_file, $start_time, $blogid_to_import);
        if (isset($ret['prime_mover_thirdparty_processing_retry'])) {  
            return $ret;
        } else {            
            return $this->cleanupBailOut($ret, $last_processor, $downloaded_info, $filename, $user_id);
        }
    }

    /**
     * Append `.wprime` only if the filename currently ends with `.tmp`.
     * Returns `$filename` unchanged if it already exists.
     *
     * @param string $filename Filename to check.
     * @return string Updated filename with `.wprime` appended, or original `$filename`.
     */
    public function getFileNameforHashing($filename = '') 
    {
        if (!is_string($filename) || '' === $filename) {
            return is_string($filename ) ? $filename : '';
        }
        
        $filename = wp_basename($filename);
        $len = strlen($filename);
        if ($len < 4 || '.tmp' !== strtolower(substr($filename, $len - 4, 4))) {
            return $filename;
        }
        
        return $filename . '.wprime';
    }
    
    /**
     * Clean up and bail out
     * @param array $ret
     * @param boolean $last_processor
     * @param string $downloaded_info
     * @param string $filename
     * @return array
     */
    protected function cleanupBailOut($ret = [], $last_processor = false, $downloaded_info = '', $filename = '', $user_id = 0)
    {
        if (isset($ret['3rdparty_current_function'])) {
            unset($ret['3rdparty_current_function']);
        }
        
        if (isset($ret['prime_mover_thirdparty_processing_retry']) && $last_processor) {
            unset($ret['prime_mover_thirdparty_processing_retry']);
        }
 
        if ($downloaded_info && $filename && $user_id) {
            delete_user_meta($user_id, hash('adler32', wp_basename($filename)));
        } 
        
        return $ret;
    }
    
    /**
     * Read uploaded part files inside import directory and delete
     * @param array $ret
     * @param string $target_file
     * @param number $start_time
     * @param number $blogid_to_import
     * @return array
     */
    public function readPartFilesAndDelete($ret = [], $target_file = '', $start_time = 0, $blogid_to_import = 0)
    {
        if (!wp_doing_cron() && !$this->getSystemAuthorization()->isUserAuthorized()) {
            return $ret;
        }
        
        if (!wp_doing_cron() && !$target_file) {
            return $ret;
        }
        
        if (wp_doing_cron()) {
            $target_file = '';
        }
        
        $import_upload_dir = $this->getSystemInitialization()->getDefaultImportFolder();
        if (!$import_upload_dir) {
            return $ret;
        }
        
        $import_upload_dir = wp_normalize_path(trailingslashit($import_upload_dir));
        $this->getSystemInitialization()->multisiteInitializeWpFilesystemApiCli(false);
        
        $files = $this->getPartFiles($import_upload_dir, $target_file);
        if (!is_array($files)) {
            return $ret;
        }
        
        $undeleted = [];
        if (!wp_doing_cron()) {
            do_action('prime_mover_log_processed_events', "Starting to clear the import uploads directory of {$target_file} part files...", $blogid_to_import, 'import', __FUNCTION__, $this);
        }
        
        $retry_timeout = apply_filters('prime_mover_retry_timeout_seconds', PRIME_MOVER_RETRY_TIMEOUT_SECONDS, __FUNCTION__);
        $result = $this->deletePartFiles($files, $ret, $start_time, $blogid_to_import, $retry_timeout, $undeleted, __FUNCTION__);
        $ret = $result['ret'];
        $undeleted = $result['undeleted'];
        
        if (!empty($result['timed_out'])) {
            return $ret;
        }
        
        if (!wp_doing_cron() && empty($undeleted)) {
            do_action('prime_mover_log_processed_events', "Success! All part files of {$target_file} are removed...", $blogid_to_import, 'import', __FUNCTION__, $this);
        }
        
        if (!wp_doing_cron() && isset($ret['prime_mover_thirdparty_processing_retry'])) {
            unset($ret['prime_mover_thirdparty_processing_retry']);
        }
        
        return $ret;
    }
    
    /**
     * Delete part files helper
     * @param array $files
     * @param array $ret
     * @param number $start_time
     * @param number $blogid_to_import
     * @param number $retry_timeout
     * @param array $undeleted
     * @param string $caller_function
     * @return array
     */
    protected function deletePartFiles($files = [], $ret = [], $start_time = 0, $blogid_to_import = 0, $retry_timeout = 0, $undeleted = [], $caller_function = '')
    {
        foreach ($files as $file) {
            $del = false;
            if (!$this->getSystemFunctions()->nonCachedFileExists($file)) {
                continue;
            }
            
            if (wp_doing_cron() && ((time() - filectime($file)) > PRIME_MOVER_CRON_DELETE_PARTFILE_INTERVALS)) {
                wp_delete_file($file);
            }
            
            if (!wp_doing_cron()) {
                $del = wp_delete_file($file);
            }
            
            if (!wp_doing_cron() && false === $del) {
                $undeleted[] = $file;
            }
            
            if (!wp_doing_cron() && ((microtime(true) - $start_time) > $retry_timeout)) {
                do_action('prime_mover_log_processed_events', "$retry_timeout seconds time out on clearing import uploads dir", $blogid_to_import, 'import', $caller_function, $this);
                
                $ret['prime_mover_thirdparty_processing_retry'] = true;
                return [
                    'ret' => $ret,
                    'undeleted' => $undeleted,
                    'timed_out' => true,
                ];
            }
        }
        
        return [
            'ret' => $ret,
            'undeleted' => $undeleted,
            'timed_out' => false,
        ];
    }
    
    /**
     * 
     * Convert a temporary into its canonical filename.

     * @param string $filename Filename or path containing `.tmp.<ext>`.
     * @return string Canonical filename, or original/empty string if not matched.
     */
    protected function getFileNameFromTmp($filename = '') 
    {
        if (!is_string($filename ) || '' === $filename) {
            return '';
        }

        $canonical = preg_replace( '/-[A-Za-z0-9]+\.tmp(\.[^.]+)$/', '$1', $filename, 1, $count );        
        if (!is_string($canonical) || 0 === $count) {
            return $filename;
        }
        
        return $canonical;
    }
    
    /**
     * Get canonical file to scan the import uploads dir
     * @param string $filename
     * @param string $tar_root
     * @param string $downloaded_info
     * @return string
     */
    protected function getCanonicalFile($filename = '', $tar_root = '', $downloaded_info = '')
    {
        $filename = wp_basename($filename);
        if (false === $this->isTmpWprime($filename) && !$downloaded_info) {
            return $this->stripDuplicates($filename);
        }
        
        $canonical_from_tmp = '';
        if (!$downloaded_info && $this->isTmpWprime($filename)) {
            $canonical_from_tmp = $this->getFileNameFromTmp($filename);
        }
        
        if ($canonical_from_tmp) {
            return $this->stripDuplicates($canonical_from_tmp);
        }
        
        if ($this->isTmpWprime($filename) && $downloaded_info && $this->isDatedWprimeFilename($downloaded_info)) {
            return "{$tar_root}.wprime";
        }
        
        if ($this->isTmpWprime($filename) && $downloaded_info) {
            return $this->stripDuplicates($downloaded_info);
        }
        
        return '';
    }

    /**
     * Strip duplicates due to multiple browser downloads of same file
     * @param string $filename
     * @return string|array|NULL
     */
    private function stripDuplicates($filename = '')
    {
        if (is_string($filename) && '' !== $filename) {
            $normalized = preg_replace('/(?:-\d+|\(\d+\))(\.wprime)$/', '$1', $filename, 1, $count);
            if (is_string($normalized) && $count > 0) {
                $filename = $normalized;
            }
        }
        
        return $filename;
    }
    
    /**
     * Detect whether a WPRIME package filename contains a valid date stamp.
     * @param string $filename Filename (or basename) to inspect.
     * @return bool True if the filename matches the dated .wprime pattern with a valid calendar date.
     */
    protected function isDatedWprimeFilename($filename = '') 
    {
        if (!is_string($filename)) {
            return false;
        }
        
        $len = strlen($filename);
        if ($len < 28 || '.wprime' !== substr($filename, $len - 7, 7)) {
            return false;
        }
        
        if (!preg_match( '/(?:^|_)(\d{2})-(\d{2})-(\d{4})_\d{4}(?:am|pm)_(?:blogid_\d+|export_package)\.wprime$/', $filename, $matches)) {
            return false;
        }
        
        return checkdate((int) $matches[1], (int) $matches[2], (int) $matches[3]);
    }
    
    /**
     * 
     * Checks if tmp.wprime file from remote URL restorations
     * 
     * @param string $filename Filename or path to inspect.
     * @return bool
     */
    protected function isTmpWprime($filename = '') 
    {
        if (!is_string($filename)) {
            return false;
        }
        
        $len = strlen($filename);        
        return $len >= 11 && '.tmp.wprime' === substr($filename, $len - 11, 11);
    }
  
    /**
     * Validate a full package file path against an expected directory without checking individual .part files.
     *
     * @param string $source_file_path Full path to the package file (e.g., '/path/to/import/site.wprime').
     * @param string $target_dir       Expected target/import directory path.
     * @return bool True if clean from traversal and inside $target_dir, false otherwise.
     */
    protected function verifyPackagePaths( $source_file_path = '', $target_dir = '') 
    {
        if (!is_string($source_file_path) || '' === $source_file_path || ! is_string($target_dir) || '' === $target_dir) {
            return false;
        }
        
        if (false !== strpos( $source_file_path, "\0" ) || false !== strpos( $target_dir, "\0" ) ) {
            return false;
        }
        
        $normalized_source = wp_normalize_path( $source_file_path );
        $filename = wp_basename( $normalized_source );
        $sanitized_name = sanitize_file_name( $filename );
        
        if ( '' === $filename || '.' === $filename || '..' === $filename || $filename !== $sanitized_name ) {
            return false;
        }
        
        $real_target_dir = realpath( wp_normalize_path($target_dir));
        if (false === $real_target_dir || !is_dir($real_target_dir)) {
            return false;
        }
        
        $real_target_dir = wp_normalize_path(trailingslashit($real_target_dir));        
        $source_dir = dirname($normalized_source);
        if ('' === $source_dir || '.' === $source_dir) {
            return false;
        }
        
        $real_source_dir = realpath($source_dir);
        if (false === $real_source_dir || ! is_dir( $real_source_dir)) {
            return false;
        }
        
        $real_source_dir_slashed = wp_normalize_path(trailingslashit($real_source_dir));
        return 0 === strpos( $real_source_dir_slashed, $real_target_dir );
    }
     
    /**
     * Fast, low-memory scan for .part files directly inside a flat directory.
     *
     * @param string $dir              Full directory path.
     * @param string $package_filename Optional clean package filename
     * @return array List of full paths to matching .part files in the directory.
     */
    private function getPartFiles($dir, $package_filename = '') 
    {
        $part_files = [];
        
        if (!is_string($dir) || '' === $dir) {
            return $part_files;
        }
        
        $has_package = is_string( $package_filename ) && '' !== $package_filename;
        $prefix = $has_package ? $package_filename . '-' : '';
        $prefix_len = $has_package ? strlen( $prefix ) : 0;
        $min_len = $prefix_len + 6; 
        
        $dir = rtrim($dir, '/\\' );
        $handle = @opendir($dir);
        
        if (false === $handle) {
            return $part_files;
        }
        
        while (false !== ($entry = readdir($handle))) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            
            $len = strlen($entry);
            if ($len < $min_len|| '.part' !== substr($entry, $len - 5, 5)) {
                continue;
            }
            
            if ($has_package && 0 !== strncmp($entry, $prefix, $prefix_len)) {
                continue;
            }
            
            $full_path = $dir . '/' . $entry;
            
            if (is_file($full_path)) {
                $part_files[] = $full_path;
            }
        }
        
        closedir($handle);
        
        return $part_files;
    }    
    
    /**
     * Set browser file upload size limit
     * @param array $args
     * @return array
     */
    public function setBrowserUploadSizeLimit(array $args )
    {
        if (!$this->getSystemAuthorization()->isUserAuthorized()) {
            return $args;
        }
        $args['prime_mover_browser_upload_limit'] = $this->getSystemInitialization()->getBrowserFileUploadSizeLimit();
        return $args;
    }
 
    /**
     * Set if local
     * @param array $args
     * @return array
     * @tested Codexonics\PrimeMoverFramework\Tests\TestPrimeMoverUploadUtilities::itSetsIfLocal()
     */
    public function setIfLocal(array $args )
    {
        if (!$this->getSystemAuthorization()->isUserAuthorized()) {
            return $args;
        }
        $args['is_local_server'] = $this->getSystemInitialization()->isLocalServer();       
        return $args;
    }
    
    /**
     * 
     * @param array $args
     * @return array
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsMinutesText()
     */
    public function setMinutesText(array $args )
    {
        $args['prime_mover_minutes_text'] = esc_html__('minutes', 'prime-mover');
        $args['prime_mover_minute_text'] = esc_html__('minute', 'prime-mover');
        return $args;
    }
    
    /**
     * Setup an upload refresh interval
     * @param array $args
     * @return array
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsUploadRefreshInterval() 
     */
    public function setUploadRefreshInterval(array $args ) 
    {
        $upload_refresh_interval = $this->getSystemInitialization()->getDefaultUploadRefreshInterval();
        $args['prime_mover_upload_refresh_interval'] = apply_filters('prime_mover_filter_upload_refresh_interval', 
            $upload_refresh_interval);
        return $args;
    }
    
    /**
     * Setup an upload error
     * @param array $args
     * @return array
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsUploadError()
     */
    public function setUploadError(array $args )
    {
        $args['prime_mover_upload_error_message'] = esc_js(
            wp_kses(
                __( 'Upload fails for blog ID {{BLOGID}}. Retry is attempted but still fails. <strong>Server Error : {{UPLOADSERVERERROR}}</strong>', 'prime-mover' ),
                [ 'strong' => [] ]
                )
            );
        return $args;
    }
    
    /**
     * Set restore image as done
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsRestoreImageAsDone()
     */
    public function setRestoreImageAsDone(array $args ) 
    {
        $args['prime_mover_complete_import_png'] = '<img src="' . esc_url_raw(plugins_url('res/img/done.png', dirname(__FILE__))) . '" />';
        return $args;
    }
    
    /**
     * Set restore as done
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsRestoreAsDone()
     */
    public function setRestoreAsDone(array $args ) 
    {
        $args['prime_mover_restore_done'] = esc_js(__('Import done.', 'prime-mover'));
        return $args;
    }
    
    /**
     * Set upload error analysis
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsUploadErrorAnalysis()
     */
    public function setUploadErrorAnalysis(array $args ) 
    {
        $args['prime_mover_upload_error_analysis'] = apply_filters('prime_mover_enable_js_error_analysis', PRIME_MOVER_JS_ERROR_ANALYSIS);
        return $args;
    }
    
    /**
     * Set Retry limit
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsRetryLimit()
     */
    public function setRetryLimit(array $args ) 
    {        
        $retry_limit = (int) PRIME_MOVER_UPLOADRETRY_LIMIT;
        $args['prime_mover_retry_limit'] = apply_filters('prime_mover_filter_retry_limit', $retry_limit);
        return $args;
    }
    
    /**
     * Get system authorization
     * @return \Codexonics\PrimeMoverFramework\classes\PrimeMoverSystemAuthorization
     */
    public function getSystemAuthorization()
    {
        return $this->getSystemChecks()->getSystemAuthorization();
    }
    
    /**
     * Get system initialization
     * @return \Codexonics\PrimeMoverFramework\classes\PrimeMoverSystemInitialization
     */
    public function getSystemInitialization()
    {
        return $this->getSystemChecks()->getSystemInitialization();
    }
    
    /**
     * Get system functions
     * @return \Codexonics\PrimeMoverFramework\classes\PrimeMoverSystemFunctions
     */
    public function getSystemFunctions()
    {
        return $this->getSystemChecks()->getSystemFunctions();
    }
    
    /**
     *
     * Get system checks
     * @return \Codexonics\PrimeMoverFramework\classes\PrimeMoverSystemChecks
     * @compatible 5.6
     */
    public function getSystemChecks()
    {
        return $this->system_checks;
    }
    
    /**
     *
     * Get uploaded chunk
     * @return number
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itIdentifiesChunk()
     */
    public function getChunk()
    {
        return $this->chunk;
    }
    
    /**
     *
     * Set uploaded chunk
     * @param int $chunk
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itProcessUploadsWhenAllSet()
     */
    public function setChunk($chunk = 0)
    {
        $this->chunk = $chunk;
    }
    
    /**
     *
     * Hooks to `wp_unique_filename` WP filter to append chunk name.
     * @param string $filename
     * @return string
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itIdentifiesChunk()
     */
    public function identifyChunk($filename = '')
    {
        if ( ! $this->getSystemAuthorization()->isUserAuthorized()) {
            return $filename;
        }
        
        if ( ! $filename) {
            return $filename;
        }
        
        if ( ! $this->getSystemInitialization()->isUploadingChunk()) {
            return $filename;
        }
        $current_chunk = $this->getChunk();
        if (! $current_chunk) {
            return $filename;
        }
        
        return $this->getChunkFilename($current_chunk, $filename);
    }
    
    /**
     *
     * Get chunk filename
     * @param int $current_chunk
     * @param string $filename
     * @return string
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itIdentifiesChunk()
     */
    public function getChunkFilename($current_chunk = 0, $filename = '')
    {
        return $filename . '-'. $current_chunk . '.part';
    }
    
    /**
     *
     * Verify chunk upload
     * @param array $upload_params
     * @param string $method
     * @return array
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itVerifiesChunkUpload() 
     */
    public function verifyChunkUpload(array $upload_params, $method = '')
    {
        if (! $this->getSystemAuthorization()->isUserAuthorized()) {
            $upload_params['error'] = esc_js(__('Unauthorized upload.', 'prime-mover'));
            return $upload_params;
        }
        
        $upload_params['error'] = esc_js(__('Chunk upload error.', 'prime-mover'));
        if ('upload' !== $method) {
            return $upload_params;
        }
        
        if (empty($upload_params['file'])) {
            return $upload_params;
        }
        
        if ( ! $this->getSystemInitialization()->isUploadingChunk()) {
            return $upload_params;
        }
        
        $ext = pathinfo($upload_params['file'], PATHINFO_EXTENSION);
        if (! $ext) {
            return $upload_params;
        }
        if ('part' === $ext) {
            unset($upload_params['error']);
        }
        
        return $upload_params;
    }
    
    /**
     * 
     * @param string $tmp_name
     * @return boolean
     */
    protected function isUploadedFile($tmp_name = '')
    {
        return is_uploaded_file($tmp_name);
    }
    
    /**
     * Validate chunk upload call
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itProcessUploadsWhenAllSet() 
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itDoesNotProcessUploadsWhenNonceFailed()
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itDoesNotProcessUploadsIfNotReallyUploaded()
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itDoesNotProcessUploadsIfNotCorrectMimeType()
     * @param array $uploads_ajax_input
     * @return boolean|array
     */
    public function validateChunkUploadCall(array $uploads_ajax_input, $blog_id = 0)
    {
        if ( ! $blog_id ) {
            return false;
        }
        /* phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended */
        $files = $_FILES;
        /* phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended */
        if (! $this->getSystemAuthorization()->isUserAuthorized() || ! isset($uploads_ajax_input['chunk'])) {
            do_action('prime_mover_log_processed_events', "Unauthorized chunk processing.", $blog_id, 'import', 'validateChunkUploadCall', $this); 
            return false;
        }        
        if (empty($uploads_ajax_input)) { 
            do_action('prime_mover_log_processed_events', "Empty uploads ajax input.", $blog_id, 'import', 'validateChunkUploadCall', $this); 
            return false;
        }
        $validated_chunk = $uploads_ajax_input['chunk'];  
        if ( ! isset($uploads_ajax_input['prime_mover_uploads_nonce']) ) {
            do_action('prime_mover_log_processed_events', "Nonce not set", $blog_id, 'import', 'validateChunkUploadCall', $this); 
            return false;
        }          
        if (!$this->getSystemFunctions()->primeMoverVerifyNonce($uploads_ajax_input['prime_mover_uploads_nonce'], 'prime_mover_uploads_nonce')) {
            do_action('prime_mover_log_processed_events', "Nonce validation failed", $blog_id, 'import', 'validateChunkUploadCall', $this);
            return false;
        }               
        if (false === $this->getSystemChecks()->primeMoverEssentialRequisites()) {
            do_action('prime_mover_log_processed_events', "Essential requisites not set", $blog_id, 'import', 'validateChunkUploadCall', $this);
            return false;
        }                      
        if ( empty($files['file']['tmp_name'] ) || empty($files['file']['name'] ) ) {
            do_action('prime_mover_log_processed_events', "Files tmp_name not set", $blog_id, 'import', 'validateChunkUploadCall', $this);
            return false;
        }            
        if ( ! $this->isUploadedFile($files['file']['tmp_name']) ) { 
            do_action('prime_mover_log_processed_events', "This file is really not uploaded.", $blog_id, 'import', 'validateChunkUploadCall', $this);
            return false;
        }       
        if (! isset($uploads_ajax_input['start']) || empty($uploads_ajax_input['end']) ||
            empty($uploads_ajax_input['chunk']) || empty($uploads_ajax_input['chunks'])) {
            do_action('prime_mover_log_processed_events', "Incomplete chunk parameter error found on chunk $validated_chunk", $blog_id, 'import', 'validateChunkUploadCall', $this);  
            return false;
        }  
        $valid_extension = false;
        if ($this->getSystemFunctions()->hasZipExtension($files['file']['name']) || $this->getSystemFunctions()->hasTarExtension($files['file']['name'])) {
            $valid_extension = true;
        }
        if ( ! $valid_extension) {
            do_action('prime_mover_log_processed_events', "This file does not have zip or wprime file extension: $validated_chunk", $blog_id, 'import', 'validateChunkUploadCall', $this); 
            return false;
        }
        do_action('prime_mover_log_processed_events', "Successfully validated uploaded chunk $validated_chunk", $blog_id, 'import', 'validateChunkUploadCall', $this);
        return $files;  
    }
    
    /**
     * Checks if package is now under assembly status
     * @param number $blog_id
     * @return mixed
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksIfPackageIsNowUnderAssembly()
     */
    public function maybePackageIsUnderAssemblyNow($blog_id = 0)
    {
        $process_id = $this->getProgressHandlers()->generateTrackerId($blog_id, 'import');
        $assembly_option = '_assembly_' . $process_id;
               
        return $this->getSystemFunctions()->getSiteOption($assembly_option, false, true, true, '', true, true);
    }
  
    /**
     * Checks if package is now assembled
     * @param number $blog_id
     * @return mixed
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksMaybePackageIsAssembled() 
     */
    public function maybePackageIsNowAssembled($blog_id = 0)
    {
        $process_id = $this->getProgressHandlers()->generateTrackerId($blog_id, 'import');
        $assembled_option = '_assembled_' . $process_id;
        
        return $this->getSystemFunctions()->getSiteOption($assembled_option, false, true, true, '', true, true);
    }
    
    /**
     * Get the actual upload progress count
     * @param number $blog_id
     * @param number $chunk
     * @return number
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itGetsActualUploadProgress()
     */
    public function getActualUploadProgress($blog_id = 0, $chunk = 0)
    {
        if ( ! $blog_id &&  ! $chunk ) {
            return $chunk;
        }
        
        $progress = [];
        $chunk = (int)$chunk;
        
        $process_id = $this->getProgressHandlers()->generateTrackerId($blog_id, 'import');
        $uploadtracker_option = '_upload_progress_' . $process_id;        
        
        $last_progress = $this->getSystemFunctions()->getSiteOption($uploadtracker_option, false, true, true, '', true, true);
        if (is_array($last_progress)) {            
            $progress = $last_progress;
        }         
        
        if ( ! in_array($chunk, $progress, true) ) {
            $progress[] = $chunk;
        }        
        
        $progress_counted = count($progress);
        $last_progress = $this->getSystemFunctions()->updateSiteOption($uploadtracker_option, $progress, true,  '', true, true); 

        return $progress_counted;        
    }
    
    /**
     * Move uploaded chunk to uploads directory
     * @param array $uploadedfile
     * @param array $upload_overrides
     * @param string $fileName
     * @return string
     * @compatible 5.6
     * @tested PrimeMoverFramework\classes\PrimeMoverSystemProcessors::primeMoverTempfileDeleteProcessor()
     */
    public function moveUploadedChunkToUploads(array $uploadedfile, array $upload_overrides, $fileName = '')
    {
        if (! $this->getSystemAuthorization()->isUserAuthorized()) {
            $ret = [];
            $ret['error'] = esc_js(__('Unauthorized upload.', 'prime-mover'));
            return $ret;
        }
        $this->getSystemInitialization()->setUploaderIdentity(true);
        add_filter('upload_dir', [ $this, 'setSpecificUploadPathForChunk' ], PHP_INT_MAX, 1);
        
        $uploads = $this->getSystemInitialization()->getInitializedWpRootUploads();
        $target_file_path = $uploads['path'] . DIRECTORY_SEPARATOR . $fileName;
        
        $this->getSystemInitialization()->initializeFs(false);
        global $wp_filesystem;
        
        $import_blog_id = $this->getSystemInitialization()->getImportBlogID();
        do_action('prime_mover_log_processed_events', "Moving chunk to uploads:", $import_blog_id, 'import', 'moveUploadedChunkToUploads', $this);
        do_action('prime_mover_log_processed_events', $uploadedfile, $import_blog_id, 'import', 'moveUploadedChunkToUploads', $this);
        
        $ongoing_assembly = $this->maybePackageIsUnderAssemblyNow($import_blog_id);        
        
        if ($wp_filesystem->exists($target_file_path) && ! $ongoing_assembly) {
            //we don't need the main file generated at this point. If it exists delete it.
            do_action('prime_mover_log_processed_events', "Main target path EXIST, deleting $target_file_path:", $import_blog_id, 'import', 'moveUploadedChunkToUploads', $this);
            $this->getSystemFunctions()->primeMoverDoDelete($target_file_path);
        }
        
        add_filter('wp_unique_filename', [ $this, 'identifyChunk' ], PHP_INT_MAX, 1);
        add_filter('wp_handle_upload', [ $this, 'verifyChunkUpload' ], PHP_INT_MAX, 2);
        add_filter("pre_transient_dirsize_cache", [$this, 'skipSlowTransient' ], PHP_INT_MAX, 2);
        
        $ret = wp_handle_upload($uploadedfile, $upload_overrides);
        
        remove_filter('wp_unique_filename', [ $this, 'identifyChunk' ], PHP_INT_MAX, 1);
        remove_filter('wp_handle_upload', [ $this, 'verifyChunkUpload' ], PHP_INT_MAX, 2);
        
        remove_filter('upload_dir', [ $this, 'setSpecificUploadPathForChunk' ], PHP_INT_MAX, 1);
        remove_filter("pre_transient_dirsize_cache", [$this, 'skipSlowTransient' ], PHP_INT_MAX, 2);
        
        $this->getSystemInitialization()->setUploaderIdentity(false);        
        
        return $ret;
    }
    
    /**
     * Skip slow transients that is creating performance issues when uploading
     * @param boolean $skip
     * @param string $transient
     * @return string|boolean
     */
    public function skipSlowTransient($skip = false, $transient = '')
    {
        if (!$this->getSystemAuthorization()->isUserAuthorized() || !$transient) {
            return $skip;
        }
        
        if ('dirsize_cache' !== $transient) {
            return $skip;
        }
        
        return null;        
    }
    
    
    /**
     * Set specific upload path for chunk
     * @param array $uploads
     * @return array
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itSetsSpecificUploadPathForChunk()
     */
    public function setSpecificUploadPathForChunk($uploads = [])
    {
        if ( ! $this->getSystemInitialization()->isUploadingChunk() || empty($uploads['path']) || empty($uploads['basedir']) ) {
            return $uploads;
        }
        
        $basedir = $uploads['basedir'];
        $upload_path_slug = $this->getSystemInitialization()->getUploadTmpPathSlug();
        
        $new_uploads_path = $basedir . DIRECTORY_SEPARATOR . $upload_path_slug;
        $uploads['path'] = $new_uploads_path;
        
        return $uploads;
    }
    
    /**
     *
     * Retrieved uploads ajax input
     * @return mixed
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itProcessUploadsWhenAllSet()
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itDoesNotProcessUploadsWhenNonceFailed() 
     */
    public function getUploadsAjaxInput()
    {
        $args		= [
            'prime_mover_uploads_nonce' => $this->getSystemInitialization()->getPrimeMoverSanitizeStringFilter(),
            'multisite_blogid_to_import' => FILTER_SANITIZE_NUMBER_INT,
            'start' => FILTER_SANITIZE_NUMBER_INT,
            'end' => FILTER_SANITIZE_NUMBER_INT,
            'chunk' => FILTER_SANITIZE_NUMBER_INT,
            'chunks' => FILTER_SANITIZE_NUMBER_INT,
            'missing_chunk_to_fix' => FILTER_SANITIZE_NUMBER_INT,
            'resume_parts_index' => FILTER_SANITIZE_NUMBER_INT,
            'resume_filepath' => $this->getSystemInitialization()->getPrimeMoverSanitizeStringFilter(),
            'resume_chunks' => FILTER_SANITIZE_NUMBER_INT
        ];

        return $this->getSystemInitialization()->getUserInput('post', $args, 'chunk_upload_ajax', 'import');
    }
    
    /**
     * Checks if we are fixing missing chunk
     * @param array $uploads_ajax_input
     * @return boolean
     * @compatible 5.6
     * @tested PrimeMoverFramework\Tests\TestPrimeMoverSystemProcessors::itProcessUploadsWhenAllSet()
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksIfFixingMissingChunk()
     */
    public function isFixingMissingChunk(array $uploads_ajax_input)
    {
        $ret = false;
        
        if (empty($uploads_ajax_input) || ! isset($uploads_ajax_input['missing_chunk_to_fix'])) {
            return $ret;
        }
        
        $missing_chunk_to_fix = (int) $uploads_ajax_input['missing_chunk_to_fix'];
        if ($missing_chunk_to_fix) {
            $ret = true;
        }
        
        return $ret;
    }
    
    /**
     * Maybe reassemble import package chunks after uploading
     * @param number $chunks
     * @param number $chunk
     * @param string $filePath
     * @param boolean $isFixingMissingChunk
     * @param number $start_time
     * @param boolean $retry_parts_merging
     * @param number $resume_parts_index
     * @param string $resume_filepath
     * @param number $resume_chunks
     * @return void|number|boolean|string[]|number[]
     */
    public function maybeReassembleImportPackageChunks($chunks = 0, $chunk = 0, $filePath = '', $isFixingMissingChunk = false, 
        $start_time = 0, $retry_parts_merging = false, $resume_parts_index = 0, $resume_filepath = '', $resume_chunks = 0)
    {
        $done = false;
        if (! $this->getSystemAuthorization()->isUserAuthorized()) {
            return;
        }        
        $import_blog_id = $this->getSystemInitialization()->getImportBlogID();
        if ($chunk === $chunks || $isFixingMissingChunk || $retry_parts_merging) {
            
            if ( ! $retry_parts_merging ) {
                $this->getSystemInitialization()->setProcessingDelay(1);
                if ( ! $this->maybePackageIsUnderAssemblyNow($import_blog_id) ) {
                    for ($i = 1; $i <= $chunks; $i++) {
                        $chunk_to_check = $filePath . '-' . $i . '.part';
                        if (! file_exists($chunk_to_check) && ! file_exists($filePath)) {
                            $i = (int) $i;
                            return $i;
                        }
                    }
                }
                if (file_exists($filePath)) {
                    return true;
                }
                
                do_action('prime_mover_log_processed_events', "Chunks all detected, READY TO ASSEMBLE", $import_blog_id, 'import', 'maybeReassembleImportPackageChunks', $this);                
            }  
            
            $process_id = $this->getProgressHandlers()->generateTrackerId($import_blog_id, 'import');
            $this->markPackageAsUnderAssembly($process_id);
            
            $index = 0;
            if ($resume_filepath && $retry_parts_merging && $resume_parts_index && $resume_chunks) {
                $filePath = $resume_filepath;
                $index = $resume_parts_index;
                $chunks = $resume_chunks;
            }
            if ( $retry_parts_merging && $this->getSystemFunctions()->nonCachedFileExists($filePath)) {
                $out = @PrimeMoverBridgeIO::call('fopen', $filePath, 'ab');
            }
            
            if ( $retry_parts_merging && ! $this->getSystemFunctions()->nonCachedFileExists($filePath)) {
                $out = @PrimeMoverBridgeIO::call('fopen', $filePath, 'wb');
            }
            if ( ! $retry_parts_merging ) {
                $out = @PrimeMoverBridgeIO::call('fopen', $filePath, 'wb');
            }
            
            for ($i = $index; $i <= $chunks; $i++) {    
                $this->maybeTestSlowZipMerging();
                $retry_timeout = apply_filters('prime_mover_retry_timeout_seconds', PRIME_MOVER_RETRY_TIMEOUT_SECONDS, 'maybeReassembleImportPackageChunks');
                if (microtime(true) - $start_time > $retry_timeout && $i) {
                    @PrimeMoverBridgeIO::call('fclose', $out);
                    $retry_parameters = ['resume_parts_index' => $i, 'resume_filepath' => $filePath, 'resume_chunks' => $chunks];
                    
                    do_action('prime_mover_log_processed_events', "Merging timeout, need to retry with the following parameters: ", $import_blog_id, 'import', 'maybeReassembleImportPackageChunks', $this);
                    do_action('prime_mover_log_processed_events', $retry_parameters, $import_blog_id, 'import', 'maybeReassembleImportPackageChunks', $this);
                    
                    return $retry_parameters;
                } 
                $in = @PrimeMoverBridgeIO::call('fopen', $filePath . '-' . $i . '.part', 'rb');
                if ($in) {
                    stream_copy_to_stream($in, $out);
                    @PrimeMoverBridgeIO::call('fclose', $in);
                    
                    do_action('prime_mover_log_processed_events', "Asssembled chunk $i back to the main zip", $import_blog_id, 'import', 'maybeReassembleImportPackageChunks', $this);
                    wp_delete_file($filePath . '-' . $i . '.part');
                }
            }
            
            $done = true;
            $this->markPackageAsAssembled($process_id);
            $this->getProgressHandlers()->primeMoverDeleteAssemblyOption($process_id);
            @PrimeMoverBridgeIO::call('fclose', $out);
        }
        
        return $done;
    }
    
    /**
     * Maybe test slow merging of zip parts
     */
    protected function maybeTestSlowZipMerging()
    {
        if (defined('PRIME_MOVER_TEST_SLOW_ZIP_MERGING') && PRIME_MOVER_TEST_SLOW_ZIP_MERGING) {
            $delay = (int) PRIME_MOVER_TEST_SLOW_ZIP_MERGING;
            $this->getSystemInitialization()->setProcessingDelay($delay);
        }
    }
    
    /**
     * Checks if retrying merging zip
     * @param array $input
     * @return boolean
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksRetryingUploadMerging()
     */
    public function isRetryingZipMerging($input = [])
    {
        return ( ! empty($input['resume_parts_index']) && ! empty($input['resume_filepath']) && ! empty($input['resume_chunks']));
    }
    
    /**
     * Mark package as under assembly
     * @param string $process_id
     */
    protected function markPackageAsUnderAssembly($process_id = '')
    {        
        $assembly_option = '_assembly_' . $process_id;
        $this->getSystemFunctions()->updateSiteOption($assembly_option, 'yes', true, '', true, true); 
    }
    
    /**
     * Mark package as assembled
     * @param string $process_id
     */
    protected function markPackageAsAssembled($process_id = '')
    {
        $assembled_option = '_assembled_' . $process_id;
        $this->getSystemFunctions()->updateSiteOption($assembled_option, 'yes', true, '', true, true); 
    }
    
    /**
     * Checks if zip type by MIME check
     * @param string $filePath
     * @return boolean
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksIfZipByMime() 
     */
    public function isZipByMime($filePath = '')
    {        
        return $this->getSystemFunctions()->isZipByMime($filePath);
    }
    
    /**
     * Do low-level checks if the file is really zip.
     * Check if the uploaded file is really zip (no WP filters here to be sure)
     * @param string $filePath
     * @return boolean
     * @compatible 5.6
     * @tested Codexonics\PrimeMoverFramework\Tests\TesPrimeMoverUploadUtilities::itChecksIfReallyZip() 
     */
    public function isReallyZip($filePath = '')
    {
        return $this->getSystemFunctions()->isReallyZip($filePath);
    }
}
