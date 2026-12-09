import { expect } from '@inpsyde/playwright-utils/build';
import { test, requireEnv, canReceiveWebhooks } from '../../utils';

const WEBHOOK_ENDPOINT = '/wp-json/zettle/v1/webhook/listen';

test.describe( 'Webhooks', () => {
	// Skip before the beforeEach disconnects the store, so a skipped run leaves the
	// connection for the other shards.
	test.skip(
		! canReceiveWebhooks(),
		'WP_BASE_URL is not publicly reachable (no ngrok) — webhook registration cannot succeed'
	);

	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePluginActive();
		await posUtils.resetOnboarding();
	} );

	test( 'POS-591 | Webhooks - Registration - Webhook is registered on connect @critical', async ( {
		posSettings,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

		await posSettings.connect( apiKey, posUtils );

		const subscriptions = await zettleApi.getWebhookSubscriptions();

		const expectedHost = new URL( process.env.WP_BASE_URL ?? '' ).host;
		const registered = subscriptions.find( ( subscription ) => {
			const destination = new URL( subscription.destination );
			return (
				destination.host === expectedHost &&
				destination.pathname === WEBHOOK_ENDPOINT &&
				subscription.eventNames.includes( 'InventoryBalanceChanged' )
			);
		} );
		expect(
			registered,
			'Assert an InventoryBalanceChanged webhook is registered for this site on PayPal POS'
		).toBeTruthy();
	} );
} );
