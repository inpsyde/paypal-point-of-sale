import { test, requireEnv } from '../../utils';

const INVALID_API_KEY =
	'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJ0ZXN0LWludmFsaWQiLCJpc3MiOiJwYXlwYWwiLCJpYXQiOjE3MDAwMDAwMDB9.SIG_INVALID_FAKE_DO_NOT_USE';

test.describe( 'Onboarding', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePluginActive();
		await posUtils.resetOnboarding();
	} );

	test( 'POS-570 | Onboarding - Connect - Valid API key connects the store @smoke @critical', async ( {
		posSettings,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

		await posSettings.connect( apiKey, posUtils );
	} );

	test( 'POS-571 | Onboarding - Connect - Invalid API key shows the Authentication failed screen @critical', async ( {
		posSettings,
	} ) => {
		await posSettings.visit();
		await posSettings.assertWelcomeState();

		await posSettings.connectButton().click();
		await posSettings.assertApiCredentialsState();

		await posSettings.submitApiKey( INVALID_API_KEY );

		await posSettings.assertInvalidCredentialsState();
	} );

	test( 'POS-646 | Onboarding - Connect - Start over after an invalid key returns to the API credentials screen @regression', async ( {
		posSettings,
	} ) => {
		await posSettings.visit();

		await posSettings.connectButton().click();
		await posSettings.assertApiCredentialsState();
		await posSettings.submitApiKey( INVALID_API_KEY );
		await posSettings.assertInvalidCredentialsState();

		await posSettings.startOverButton().click();
		await posSettings.assertApiCredentialsState();
	} );

	test( 'POS-572 | Onboarding - Disconnect - Reconnect restores the connected state @regression', async ( {
		posSettings,
		posUtils,
	} ) => {
		test.setTimeout( 10 * 60_000 );

		const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

		await posSettings.connect( apiKey, posUtils );
		await posSettings.disconnect();
		await posSettings.assertWelcomeState();

		await posSettings.connect( apiKey, posUtils );
	} );

	test( 'POS-577 | Onboarding - Disconnect - Disconnect returns to the welcome screen @critical', async ( {
		posSettings,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		const apiKey = requireEnv( 'PAYPAL_POS_API_KEY' );

		await posSettings.connect( apiKey, posUtils );
		await posSettings.disconnect();
		await posSettings.assertWelcomeState();
	} );
} );
