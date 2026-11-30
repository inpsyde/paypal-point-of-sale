import { expect } from '@inpsyde/playwright-utils/build';
import {
	test,
	requireEnv,
	ensurePluginState,
	resetOnboarding,
	canReceiveWebhooks,
	ZettleApiClient,
} from '../../utils';
import { e2ePlugins } from '../../resources';

const WEBHOOK_ENDPOINT = '/wp-json/zettle/v1/webhook/listen';
const CLIENT_ID = 'de149dc7-44b5-4390-ab64-88e301771f06';

test.describe( 'Webhooks', () => {
	// Skip before the beforeEach disconnects the store, so a skipped run leaves the
	// connection for the other shards.
	test.skip(
		! canReceiveWebhooks(),
		'WP_BASE_URL is not publicly reachable (no ngrok) — webhook registration cannot succeed'
	);

	test.beforeEach( async ( { requestUtils, plugins, cli } ) => {
		await ensurePluginState( requestUtils, plugins, e2ePlugins.paypalPos );
		await resetOnboarding( cli );
	} );

	test( 'POS-591 | Registered on Connect @critical', async ( {
		posSettings,
		cli,
		request,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

		await posSettings.connect( apiKey, cli );

		const zettleApi = new ZettleApiClient( request );
		await zettleApi.authenticate( CLIENT_ID, apiKey );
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
