<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use MediaWiki\Config\Config;
use MediaWiki\Json\FormatJson;
use MediaWiki\MediaWikiServices;

/**
 * Minimal client of the OpenAI Chat Completions API (also usable with OpenAI compatible servers, e.g. local LLMs, via $wgDanteBotApiUrl).
 * Uses MediaWiki's HTTP layer, so the wiki's proxy settings apply.
 */
class ChatClient {

  /** Model ids of the /models list which cannot be used for chatting */
  private const NON_CHAT = '/(embedding|tts|whisper|dall-e|davinci|babbage|audio|realtime|transcribe|moderation|image|search|instruct|computer-use|sora)/i';

  /** @param Config $config */
  public function __construct( private Config $config ) {
  }

  /**
   * API key: $wgDanteBotApiKey, else the environment variable OPENAI_API_KEY.
   *
   * @return string
   */
  private function apiKey(): string {
    $key = trim( (string)$this->config->get( 'DanteBotApiKey' ) );
    return $key !== '' ? $key : trim( (string)getenv( 'OPENAI_API_KEY' ) );
  }

  /** @return bool Whether an API key is available */
  public function isConfigured(): bool {
    return $this->apiKey() !== '';
  }

  /**
   * Ask the model for the next answer.
   *
   * @param array[] $messages [ [ 'role', 'content' ], ... ] including the system prompt
   * @param array $settings Conversation settings (see BotTranscript)
   * @return array [ 'content', 'model', 'usage' => [...], 'finish_reason', 'duration' ]
   * @throws BotException
   */
  public function chat( array $messages, array $settings ): array {
    $body = [ 'model' => $settings['model'], 'messages' => $messages ];
    if ( $settings['temperature'] !== null ) { $body['temperature'] = (float)$settings['temperature']; }  // only when set: reasoning models refuse it
    if ( $settings['max_tokens'] !== null ) { $body['max_completion_tokens'] = (int)$settings['max_tokens']; }  // successor of max_tokens, includes reasoning tokens
    if ( $settings['reasoning_effort'] !== '' ) { $body['reasoning_effort'] = $settings['reasoning_effort']; }
    $start = microtime( true );
    $r = $this->request( 'POST', '/chat/completions', $body );
    $duration = round( microtime( true ) - $start, 1 );
    $choice = $r['choices'][0] ?? null;
    if ( !is_array( $choice ) ) { throw new BotException( 'The service returned no answer.' ); }
    $msg = $choice['message'] ?? [];
    $content = is_string( $msg['content'] ?? null ) ? $msg['content'] : '';
    if ( $content === '' && is_string( $msg['refusal'] ?? null ) ) { $content = $msg['refusal']; }  // the model refused to answer
    $u = is_array( $r['usage'] ?? null ) ? $r['usage'] : [];
    $usage = [ 'prompt_tokens' => (int)( $u['prompt_tokens'] ?? 0 ), 'completion_tokens' => (int)( $u['completion_tokens'] ?? 0 ), 'total_tokens' => (int)( $u['total_tokens'] ?? 0 ) ];
    $reasoning = (int)( $u['completion_tokens_details']['reasoning_tokens'] ?? 0 );
    if ( $reasoning > 0 ) { $usage['reasoning_tokens'] = $reasoning; }  // part of completion_tokens
    $cached = (int)( $u['prompt_tokens_details']['cached_tokens'] ?? 0 );
    if ( $cached > 0 ) { $usage['cached_tokens'] = $cached; }  // part of prompt_tokens, cheaper
    return [ 'content' => $content, 'model' => (string)( $r['model'] ?? $settings['model'] ), 'usage' => $usage, 'finish_reason' => (string)( $choice['finish_reason'] ?? '' ), 'duration' => $duration ];
  }

  /**
   * Ids of the models offered by the service which are suitable for chatting, sorted.
   *
   * @return string[]
   * @throws BotException
   */
  public function listModels(): array {
    $r = $this->request( 'GET', '/models', null );
    $ids = [];
    foreach ( ( is_array( $r['data'] ?? null ) ? $r['data'] : [] ) as $m ) {
      $id = is_array( $m ) ? (string)( $m['id'] ?? '' ) : '';
      if ( $id !== '' && !preg_match( self::NON_CHAT, $id ) ) { $ids[] = $id; }
    }
    sort( $ids );
    return $ids;
  }

  /**
   * One JSON request to the service.
   *
   * @param string $method GET or POST
   * @param string $path Path below $wgDanteBotApiUrl
   * @param array|null $body JSON body for POST
   * @return array Decoded response
   * @throws BotException
   */
  private function request( string $method, string $path, ?array $body ): array {
    $key = $this->apiKey();
    if ( $key === '' ) { throw new BotException( 'No API key configured: set $wgDanteBotApiKey or the environment variable OPENAI_API_KEY.' ); }
    $url = rtrim( (string)$this->config->get( 'DanteBotApiUrl' ), '/' ) . $path;
    $options = [ 'method' => $method, 'timeout' => (int)$this->config->get( 'DanteBotTimeout' ), 'connectTimeout' => 15 ];
    if ( $body !== null ) { $options['postData'] = FormatJson::encode( $body, false, FormatJson::ALL_OK ); }  // a string is sent as raw body
    $req = MediaWikiServices::getInstance()->getHttpRequestFactory()->create( $url, $options, __METHOD__ );
    $req->setHeader( 'Authorization', 'Bearer ' . $key );
    $req->setHeader( 'Content-Type', 'application/json' );
    $req->setHeader( 'Accept', 'application/json' );
    $status = $req->execute();
    $code = $req->getStatus();
    $data = FormatJson::decode( (string)$req->getContent(), true );
    if ( is_array( $data ) && isset( $data['error'] ) ) {  // error reported by the service
      $err = $data['error'];
      $text = is_array( $err ) ? (string)( $err['message'] ?? $err['code'] ?? 'unknown error' ) : (string)$err;
      wfDebugLog( 'DanteInbox', "DanteBot $method $path: HTTP $code: $text" );
      throw new BotException( "The service reported an error (HTTP $code): $text" );
    }
    if ( !$status->isOK() || !is_array( $data ) ) {  // network problem or non-JSON answer
      $why = $code ? "HTTP $code" : $status->getWikiText( false, false, 'en' );
      wfDebugLog( 'DanteInbox', "DanteBot $method $path failed: $why" );
      throw new BotException( "The service could not be reached or sent an invalid response ($why)." );
    }
    return $data;
  }
}
