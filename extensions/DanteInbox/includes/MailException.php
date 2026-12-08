<?php
namespace MediaWiki\Extension\DanteInbox;

use RuntimeException;

/** Error while talking to a mail server or while parsing account settings. Messages must never contain passwords. */
class MailException extends RuntimeException {
}
