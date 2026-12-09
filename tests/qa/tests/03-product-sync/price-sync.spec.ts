import { expect } from '@inpsyde/playwright-utils/build';
import {
	test,
	requireEnv,
	createProduct,
	getCurrency,
	setCurrency,
	PriceSyncMode,
} from '../../utils';
import { posCurrencyMismatchProduct } from './src';

test.describe( 'Product Sync (WC → POS) - Price sync', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();
	} );

	test( 'POS-590 | Price sync - Store currency - Prices sync after a currency change @regression', async ( {
		wcProductEdit,
		posSettings,
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		// Known bug POS-679 (https://inpsyde.atlassian.net/browse/POS-679): the settings page
		// still shows "Prices syncing: Yes" after the currency mismatch. Remove once it's fixed;
		// Playwright reports this test as failing as soon as it passes.
		test.fail( true, 'Known bug POS-679' );
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posCurrencyMismatchProduct.name;
		// Arbitrary currency that won't match the connected PayPal POS sandbox account.
		const MISMATCHED_CURRENCY = 'JPY';

		const originalCurrency = await getCurrency( wooCommerceApi );
		const originalPriceSyncStrategy = await posUtils.getPriceSyncStrategy();
		const product = await createProduct(
			wooCommerceApi,
			posCurrencyMismatchProduct
		);

		try {
			await test.step( 'Change the store currency to one PayPal POS does not use', async () => {
				await setCurrency( wooCommerceApi, MISMATCHED_CURRENCY );

				// Any wp-admin request re-evaluates the currency comparison and force-disables
				// price sync (SyncModule::run()) — visiting the POS settings page is enough.
				await posSettings.visit();
				await posSettings.assertPriceSyncDisabled();
				expect(
					await posUtils.getPriceSyncStrategy(),
					'Assert price sync strategy is forced to disabled after currency mismatch'
				).toBe( PriceSyncMode.DISABLED );
			} );

			await test.step( 'Try to enable price sync again', async () => {
				// Manually re-enabling it doesn't stick while the currencies still mismatch —
				// the next admin request re-forces it back to disabled.
				await posUtils.setPriceSyncStrategy( PriceSyncMode.ENABLED );
				await posSettings.visit();
				expect(
					await posUtils.getPriceSyncStrategy(),
					'Assert manually re-enabled price sync reverts to disabled on next admin load'
				).toBe( PriceSyncMode.DISABLED );
			} );

			await test.step( 'Update the product price and sync it', async () => {
				await wcProductEdit.visitExisting( product.id );
				await wcProductEdit.setRegularPrice( '30.00' );
				await wcProductEdit.update();
				await wcProductEdit.assertNoErrors();

				await posUtils.syncAndAssertStatus(
					PRODUCT_NAME,
					'synced',
					product.id
				);

				const remoteProduct = await posUtils.getSyncedPosProduct(
					product.id
				);
				expect(
					remoteProduct,
					'Assert product still syncs to the PayPal POS product library'
				).toBeDefined();
				expect(
					remoteProduct?.variants?.[ 0 ]?.price?.amount,
					'Assert price was not synced to the PayPal POS product library'
				).toBeFalsy();
			} );
		} finally {
			await setCurrency( wooCommerceApi, originalCurrency );
			// The plugin persisted DISABLED while the currency mismatched and never re-enables
			// it. Restore only after the currency, or the next admin request re-forces it.
			await posUtils.setPriceSyncStrategy( originalPriceSyncStrategy );
			await posUtils.deleteProduct( product.id );
			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );
} );
