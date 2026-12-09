import { expect } from '@inpsyde/playwright-utils/build';
import { uniqueValue } from '../../../../utils';
import type { RejectedSyncCase } from '../test-scenarios/rejected-sync.scenario';

const tooManyAttributeNames = [ 'Color', 'Size', 'Material', 'Style' ];

const tooManyVariationsCount = 100;
const tooManyVariationSizes = Array.from(
	{ length: tooManyVariationsCount },
	( _, i ) => `Size ${ i + 1 }`
);

const tooLongTitle = `POS-647 ${ 'A'.repeat( 250 ) }`; // 258 chars total

const noRatesTaxClassName = uniqueValue( 'POS-650 No Rates' );

export const rejectedSyncCases: RejectedSyncCase[] = [
	{
		title: 'POS-573 | Product sync - Rejected products - Draft product is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-573 Draft Product' ),
			status: 'draft',
			regular_price: '9.99',
		},
		expectedStatus: 'not-published',
	},
	{
		title: 'POS-643 | Product sync - Rejected products - Unsupported product type is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-643 Grouped Product' ),
			type: 'grouped',
		},
		expectedStatus: 'unsupported-product-type',
	},
	{
		title: 'POS-644 | Product sync - Rejected products - Variable product with more than 3 variation attributes is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-644 Too Many Attributes' ),
			type: 'variable',
			attributes: tooManyAttributeNames.map( ( name ) => ( {
				name,
				variation: true,
				visible: true,
				options: [ 'A', 'B' ],
			} ) ),
		},
		expectedStatus: 'too-many-variant-options',
		beforeSync: async ( { wooCommerceApi }, productId ) => {
			await wooCommerceApi.createProductVariation( productId, {
				attributes: tooManyAttributeNames.map( ( name ) => ( {
					name,
					option: 'A',
				} ) ),
				regular_price: '10.00',
			} );
		},
	},
	{
		title: 'POS-645 | Product sync - Rejected products - Variable product with more than 99 variations is not synced @regression',
		timeout: 10 * 60_000,
		productData: {
			name: uniqueValue( 'POS-645 Too Many Variations' ),
			type: 'variable',
			attributes: [
				{
					name: 'Size',
					variation: true,
					visible: true,
					options: tooManyVariationSizes,
				},
			],
		},
		expectedStatus: 'too-many-variants',
		beforeSync: async ( { requestUtils }, productId ) => {
			// WooCommerceApi has no batch variation call yet (M6).
			await requestUtils.rest( {
				path: `/wc/v3/products/${ productId }/variations/batch`,
				method: 'POST',
				data: {
					create: tooManyVariationSizes.map( ( size ) => ( {
						attributes: [ { name: 'Size', option: size } ],
						regular_price: '10.00',
					} ) ),
				},
				timeout: 5 * 60_000,
			} );
		},
	},
	{
		title: 'POS-647 | Product sync - Rejected products - Title over 256 characters is not synced @regression',
		productData: {
			name: uniqueValue( tooLongTitle ),
			regular_price: '10.00',
		},
		expectedStatus: 'not-synced',
	},
	{
		title: 'POS-650 | Product sync - Rejected products - Unconfigured tax class is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-650 No Tax Rate' ),
			regular_price: '15.00',
		},
		expectedStatus: 'no-tax-rate',
		// A new tax class has no rates.
		beforeCreate: async ( { requestUtils } ) => {
			const taxClass = await requestUtils.rest< { slug: string } >( {
				path: '/wc/v3/taxes/classes',
				method: 'POST',
				data: { name: noRatesTaxClassName },
			} );
			return { tax_class: taxClass.slug };
		},
		afterSync: async ( { wcStatusLogs }, productId ) => {
			const logContent = await wcStatusLogs.viewLatestLogForSource(
				'paypal-point-of-sale'
			);
			// The log file holds the whole day, so match this product's line
			// (ExportProductJob: "Skipping <class> <id>, not syncable because: ...").
			expect(
				logContent,
				'Assert plugin log records the "No tax rate" rejection reason for this product'
			).toMatch(
				new RegExp(
					`\\b${ productId }, not syncable because: [^\\n]*No tax rate`
				)
			);
		},
		afterDelete: async ( { requestUtils }, productData ) => {
			await requestUtils.rest( {
				path: `/wc/v3/taxes/classes/${ productData.tax_class }`,
				method: 'DELETE',
				params: { force: true },
			} );
		},
	},
	{
		title: 'POS-651 | Product sync - Rejected products - Hidden catalog visibility is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-651 Hidden Catalog Visibility' ),
			regular_price: '10.00',
			catalog_visibility: 'hidden',
		},
		expectedStatus: 'not-visible',
	},
	{
		title: 'POS-665 | Product sync - Rejected products - Private product is not synced @regression',
		productData: {
			name: uniqueValue( 'POS-665 Private Product' ),
			regular_price: '10.00',
			status: 'private',
		},
		expectedStatus: 'not-published',
	},
];
