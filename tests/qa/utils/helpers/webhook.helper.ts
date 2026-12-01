import * as crypto from 'crypto';

/**
 * Whether PayPal POS can reach this site, which webhook registration needs:
 * ngrok is on, or the base URL is not a local one.
 */
export function canReceiveWebhooks(): boolean {
	return (
		process.env.NGROK_ENABLED === 'true' ||
		! /localhost|127\.0\.0\.1/.test( process.env.WP_BASE_URL ?? '' )
	);
}

/**
 * Sign a webhook payload the same way PayPal POS/Zettle does, for simulating incoming webhooks.
 * @param timestamp
 * @param payloadString
 * @param signingKey
 */
export function signWebhookPayload(
	timestamp: string,
	payloadString: string,
	signingKey: string
): string {
	return crypto
		.createHmac( 'sha256', signingKey )
		.update( `${ timestamp }.${ payloadString }` )
		.digest( 'hex' );
}
