import {
	test as setup,
	setupSiteVisibility,
	ensureWooCommerceApiKeys,
	setupGeneralSettings,
	setupTaxes,
} from '../../utils';

setup( 'Setup: Permalinks', async ( { requestUtils } ) => {
	await requestUtils.setPermalinks( '/%postname%/' );
} );

setup( 'Setup: WooCommerce site visibility', async ( { wooCommerceUtils } ) => {
	await setupSiteVisibility( wooCommerceUtils );
} );

setup(
	'Setup: WooCommerce API keys',
	async ( { wooCommerceUtils, wooCommerceApi } ) => {
		await ensureWooCommerceApiKeys( wooCommerceUtils, wooCommerceApi );
	}
);

setup( 'Setup: WooCommerce general settings', async ( { wooCommerceApi } ) => {
	await setupGeneralSettings( wooCommerceApi );
} );

setup( 'Setup: WooCommerce taxes', async ( { wooCommerceUtils } ) => {
	await setupTaxes( wooCommerceUtils );
} );
