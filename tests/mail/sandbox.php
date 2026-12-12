<?php
/** Disposable native-mail fixture. Never install on an existing site. */
if (!defined('SN_MAIL_TEST_SANDBOX') || SN_MAIL_TEST_SANDBOX !== true
    || WP_ENVIRONMENT_TYPE !== 'local' || DB_HOST !== 'mail-db:3306'
    || !preg_match('/^sn_mail_[a-f0-9]+_test$/D', DB_NAME)) {
    throw new RuntimeException('Wrong synthetic mail target');
}
add_filter('pre_http_request', static fn()=>new WP_Error('synthetic_egress_blocked','External HTTP disabled'), 1);
add_filter('wp_mail_from', static fn()=>'sender@example.invalid');
require_once ABSPATH.WPINC.'/PHPMailer/Exception.php';
require_once ABSPATH.WPINC.'/PHPMailer/PHPMailer.php';
require_once ABSPATH.WPINC.'/PHPMailer/SMTP.php';
require_once ABSPATH.WPINC.'/class-wp-phpmailer.php';
class SN_Native_Mail_Capture extends WP_PHPMailer {
    public array $deliveries = [];
    protected function smtpSend($header, $body) {
        $this->deliveries[]=['to'=>$this->getToAddresses(),'cc'=>$this->getCcAddresses(),'bcc'=>$this->getBccAddresses(),
            'subject'=>$this->Subject,'body'=>$this->Body,'reply'=>$this->getReplyToAddresses(),'attachments'=>$this->getAttachments()];
        return true;
    }
}
$GLOBALS['phpmailer']=new SN_Native_Mail_Capture(true);
add_action('phpmailer_init', static function($mailer) {
    if (!($mailer instanceof SN_Native_Mail_Capture)) { throw new RuntimeException('Real mail transport forbidden'); }
    $mailer->isSMTP();
}, 10);
