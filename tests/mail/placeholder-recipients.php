<?php
/** Real PHPMailer regression; no WordPress bootstrap, database or transport. */
if (PHP_SAPI !== 'cli') { exit(1); }
$core = getenv('SN_MAIL_WP_CORE');
if (!$core || !is_file($core.'/wp-includes/PHPMailer/PHPMailer.php')) { throw new RuntimeException('WordPress source path required'); }
define('ABSPATH', rtrim($core, '/').'/');
require ABSPATH.'wp-includes/PHPMailer/Exception.php';
require ABSPATH.'wp-includes/PHPMailer/PHPMailer.php';
require ABSPATH.'wp-includes/plugin.php';
require dirname(__DIR__,2).'/includes/class-sn-placeholder-email-guard.php';
class SN_Test_Mail_Capture extends \PHPMailer\PHPMailer\PHPMailer {
    public int $transport_calls = 0;
    protected function smtpSend($header, $body) { ++$this->transport_calls; return true; }
}
$checks=0;
function mail_ok($value, $label) { global $checks; if (!$value) { throw new RuntimeException('FAIL '.$label); } ++$checks; echo 'PASS '.$label.PHP_EOL; }
function mail_fixture(): SN_Test_Mail_Capture {
    $m=new SN_Test_Mail_Capture(true);$m->isSMTP();$m->setFrom('sender@example.invalid','Synthetic sender');$m->Subject='Synthetic test';$m->Body='Synthetic message';return $m;
}
SN_Placeholder_Email_Guard::register();SN_Placeholder_Email_Guard::register();
mail_ok(has_action('phpmailer_init',[SN_Placeholder_Email_Guard::class,'filter_recipients'])===PHP_INT_MAX,'late delivery hook is registered idempotently');
foreach (['addAddress'=>'getToAddresses','addCC'=>'getCcAddresses','addBCC'=>'getBccAddresses'] as $add=>$read) {
    $m=mail_fixture();$m->$add('ordinary@example.invalid','Ordinary name');$before=$m->$read();
    do_action_ref_array('phpmailer_init',[&$m]);
    mail_ok($m->$read()===$before,'ordinary '.$add.' remains byte-for-byte unchanged');
    mail_ok($m->send() && $m->transport_calls===1,'ordinary '.$add.' reaches only the capture transport');
    $m=mail_fixture();$m->$add('mobile@sn-customer.local','Mobile');do_action_ref_array('phpmailer_init',[&$m]);
    mail_ok($m->$read()===[],'placeholder removed from '.$add);
    try { $m->send();$rejected=false; } catch (\PHPMailer\PHPMailer\Exception $e) { $rejected=true; }
    mail_ok($rejected && $m->transport_calls===0,'placeholder-only '.$add.' fails before SMTP transport');
    $m=mail_fixture();$m->$add('mobile@SN-CUSTOMER.LOCAL','Mobile');$m->$add('ordinary@example.invalid','Ordinary name');
    do_action_ref_array('phpmailer_init',[&$m]);
    mail_ok($m->$read()===[['ordinary@example.invalid','Ordinary name']],'mixed and uppercase '.$add.' retain only real recipient and name');
    mail_ok($m->send() && $m->transport_calls===1,'mixed '.$add.' still delivers to capture');
}
$m=mail_fixture();$m->addAddress('mobile@sn-customer.local');$m->addCC('copy@example.invalid','Copy');$m->addBCC('blind@example.invalid','Blind');$m->addReplyTo('reply@sn-customer.local','Reply');$m->addCustomHeader('X-Synthetic','unchanged');
$before=[$m->From,$m->FromName,$m->Subject,$m->Body,$m->getReplyToAddresses(),$m->getCustomHeaders()];
do_action_ref_array('phpmailer_init',[&$m]);
mail_ok($m->getToAddresses()===[] && $m->getCcAddresses()===[['copy@example.invalid','Copy']] && $m->getBccAddresses()===[['blind@example.invalid','Blind']],'real Cc/Bcc survive removal of all To recipients');
mail_ok([$m->From,$m->FromName,$m->Subject,$m->Body,$m->getReplyToAddresses(),$m->getCustomHeaders()]===$before,'sender, reply-to, subject, body and custom headers are not changed');
mail_ok($m->send() && $m->transport_calls===1,'Cc/Bcc-only mixed message remains deliverable');
foreach (['mobile@sub.sn-customer.local','mobile@sn-customer.local.example.invalid','mobile@sn-customer.localhost','sn-customer.local@example.invalid'] as $address) {
    $m=mail_fixture();$m->addAddress($address,'Keep');do_action_ref_array('phpmailer_init',[&$m]);
    mail_ok($m->getToAddresses()===[[$address,'Keep']],'similar domain is retained: '.$address);
}
$m=mail_fixture();$m->addAddress('ordinary@example.invalid','mobile@sn-customer.local');do_action_ref_array('phpmailer_init',[&$m]);
mail_ok($m->getToAddresses()===[['ordinary@example.invalid','mobile@sn-customer.local']],'display name is never used as recipient domain');
echo 'MAIL_GUARD_TOTAL '.$checks.PHP_EOL;
