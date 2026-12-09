<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use Exception;

/**
 * Error during a bot conversation (configuration, network, or an error reported by the language model service).
 */
class BotException extends Exception {
}
