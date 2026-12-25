<?php

declare(strict_types=1);

if ( ! function_exists( 'is_email' ) ) {
	function is_email( string $email ): string|false {
		return false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ? false : $email;
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	/** Keeps each email in cetech_de_test_mails. An address in cetech_de_test_mail_refuses is refused, or throws what is set for it. */
	function wp_mail( string|array $to, string $subject, string $message, string|array $headers = '', string|array $attachments = [] ): bool {
		$answer = $GLOBALS['cetech_de_test_mail_refuses'][ (string) $to ] ?? null;
		if ( $answer instanceof \Throwable ) {
			throw $answer;
		}
		$GLOBALS['cetech_de_test_mails'][] = [ 'to' => $to, 'subject' => $subject, 'body' => $message, 'headers' => $headers ];

		return null === $answer;
	}
}
