import { test as setup, requireEnv } from '../../utils';

setup( 'Connect PayPal POS', async ( { posSettings, posUtils } ) => {
	const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

	await posUtils.ensurePluginActive();
	await posUtils.resetOnboarding();

	await posSettings.connect( apiKey, posUtils );
} );
