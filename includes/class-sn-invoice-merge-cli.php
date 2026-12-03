<?php
if (!defined('ABSPATH')) { exit; }

/** Private operator interface. No AJAX/REST handler and no automatic schema/data migration. */
final class SN_Invoice_Merge_CLI
{
    private static function private_path(string $path,bool $existing): string
    {
        $parent=realpath(dirname($path));$web=realpath(ABSPATH);
        if(!$parent || !$web || is_link($path) || $parent===$web || strpos($parent,$web.DIRECTORY_SEPARATOR)===0
            || preg_match('#^/(?:var/)?tmp(?:/|$)#',$parent) || (fileperms($parent)&0077)!==0)throw new RuntimeException('Use an existing private 0700 directory outside the web root and shared temporary space');
        $resolved=$parent.DIRECTORY_SEPARATOR.basename($path);
        if($existing && (!is_file($resolved) || filesize($resolved)>52428800 || (fileperms($resolved)&0077)!==0))throw new RuntimeException('Private 0600 input file required');
        return $resolved;
    }

    private static function input(array $args,string $key): array
    {
        $name=self::private_path((string)($args[$key]??''),true);
        $value=json_decode((string)file_get_contents($name),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($value))throw new RuntimeException('JSON object required');
        return $value;
    }

    private static function output(array $value): void
    {
        WP_CLI::line(SN_Invoice_Merge_Projection::canonical_json($value));
    }

    /**
     * Inspect or operate an explicitly reviewed canonical group. Writes are disabled by default.
     *
     * ## OPTIONS
     *
     * <operation>
     * : fingerprint, dry-run, backup, install, apply, rollback, or issue-stage.
     * [--scope=<file>]
     * : Private reviewed JSON specification.
     * [--snapshot=<sha256>]
     * : Exact fresh dry-run data fingerprint.
     * [--backup=<file>]
     * : Private backup file for apply.
     * [--backup-sha256=<sha256>]
     * : Exact backup byte checksum.
     * [--destination=<file>]
     * : New backup filename in an existing 0700 private directory.
     * [--canonical=<id>]
     * : Explicit canonical invoice for reversal or controlled continuation.
     * [--amount=<decimal>]
     * : Controlled next-stage amount, never greater than verified outstanding.
     * [--reason=<text>]
     * : Audited operator reason.
     */
    public function __invoke(array $positional,array $args): void
    {
        try{
            if(!current_user_can('manage_options') || get_current_user_id()<1)throw new RuntimeException('Authenticated administrator required; select the existing operator with --user');
            $op=$positional[0]??'';
            if($op==='fingerprint'){self::output(['version'=>SN_VERSION,'runtime_sha256'=>SN_Invoice_Merge::runtime_digest(),'data_writes'=>0]);return;}
            if($op==='install'){SN_Invoice_Merge::install();self::output(['schema'=>SN_Invoice_Merge::SCHEMA,'original_rows_changed'=>0]);return;}
            if($op==='rollback'){self::output(SN_Invoice_Merge::rollback((int)($args['canonical']??0),(string)($args['snapshot']??''),(string)($args['reason']??'')));return;}
            if($op==='issue-stage'){self::output(SN_Invoice_Merge::issue_next_stage((int)($args['canonical']??0),(string)($args['snapshot']??''),(string)($args['amount']??''),(string)($args['reason']??'')));return;}
            $spec=self::input($args,'scope');
            if($op==='dry-run'){self::output(SN_Invoice_Merge::dry_run($spec));return;}
            if($op==='backup'){
                $backup=SN_Invoice_Merge::backup($spec,(string)($args['snapshot']??''));
                $name=self::private_path((string)($args['destination']??''),false);
                $old=umask(0077);
                try{$stream=fopen($name,'x');if(!$stream)throw new RuntimeException('Backup already exists or cannot be exclusively created');
                    try{if(!chmod($name,0600))throw new RuntimeException('Private backup permissions failed');$bytes=SN_Invoice_Merge_Projection::canonical_json($backup);
                        if(fwrite($stream,$bytes)!==strlen($bytes)||!fflush($stream))throw new RuntimeException('Complete backup write failed');
                    }finally{fclose($stream);}
                }finally{umask($old);}
                self::output(['backup_sha256'=>hash_file('sha256',$name),'snapshot'=>$backup['snapshot_hash'],'original_rows_changed'=>0]);return;
            }
            if($op==='apply'){
                $file=self::private_path((string)($args['backup']??''),true);
                if(!hash_equals(hash_file('sha256',$file),(string)($args['backup-sha256']??'')))throw new RuntimeException('Backup byte checksum mismatch');
                self::output(SN_Invoice_Merge::apply($spec,(string)($args['snapshot']??''),self::input($args,'backup'),(string)$args['backup-sha256'],(string)($args['reason']??'')));return;
            }
            throw new RuntimeException('Unknown merge operation');
        }catch(Throwable $error){WP_CLI::error($error->getMessage());}
    }
}

if(defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')){WP_CLI::add_command('sn invoice-merge',SN_Invoice_Merge_CLI::class);}
