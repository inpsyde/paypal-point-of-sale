import { test as teardown } from '../../utils';

teardown( 'Reset PayPal POS state', async ( { posUtils } ) => {
	await posUtils.ensurePluginActive();
	await posUtils.resetOnboarding();
} );
