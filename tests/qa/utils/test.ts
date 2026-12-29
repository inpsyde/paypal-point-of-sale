import { test as base, BaseExtend } from '@inpsyde/playwright-utils/build';
import { PosSettingsPage } from './admin/pos-settings.pom';
import { WcProductsPage } from './admin/wc-product-list.pom';
import { WcProductEditPage } from './admin/wc-product-edit.pom';
import { WcStatusLogsPage } from './admin/wc-status-logs.pom';
import { ZettleApiClient } from './api/zettle-api';
import { PosUtils } from './helpers/pos-utils.helper';

type ProjectExtend = BaseExtend & {
	posSettings: PosSettingsPage;
	wcProducts: WcProductsPage;
	wcProductEdit: WcProductEditPage;
	wcStatusLogs: WcStatusLogsPage;
	posUtils: PosUtils;
};

type WorkerExtend = {
	zettleApi: ZettleApiClient;
};

const test = base.extend< ProjectExtend, WorkerExtend >( {
	// Worker-scoped, so the client requests one token per worker, on its first call.
	// Tests that call the API still need requireEnv( 'PAYPAL_POS_API_KEY' ) first.
	zettleApi: [
		async ( { playwright }, use ) => {
			const request = await playwright.request.newContext();
			await use(
				new ZettleApiClient(
					request,
					process.env.PAYPAL_POS_API_KEY ?? ''
				)
			);
			await request.dispose();
		},
		{ scope: 'worker' },
	],
	posSettings: async ( { page, sitePrefixRef }, use ) => {
		await use(
			new PosSettingsPage( {
				page,
				sitePrefix: () => sitePrefixRef.current,
			} )
		);
	},
	wcProducts: async ( { page, sitePrefixRef }, use ) => {
		await use(
			new WcProductsPage( {
				page,
				sitePrefix: () => sitePrefixRef.current,
			} )
		);
	},
	wcProductEdit: async ( { page, sitePrefixRef }, use ) => {
		await use(
			new WcProductEditPage( {
				page,
				sitePrefix: () => sitePrefixRef.current,
			} )
		);
	},
	wcStatusLogs: async ( { page, sitePrefixRef }, use ) => {
		await use(
			new WcStatusLogsPage( {
				page,
				sitePrefix: () => sitePrefixRef.current,
			} )
		);
	},
	posUtils: async (
		{
			cli,
			requestUtils,
			plugins,
			wooCommerceUtils,
			wooCommerceApi,
			posSettings,
			wcProducts,
			zettleApi,
		},
		use
	) => {
		await use(
			new PosUtils( {
				cli,
				requestUtils,
				plugins,
				wooCommerceUtils,
				wooCommerceApi,
				posSettings,
				wcProducts,
				zettleApi,
			} )
		);
	},
} );

export { test };
export type { ProjectExtend as BaseExtend };
