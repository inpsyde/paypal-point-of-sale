import * as path from 'path';
import type { PluginZipEntry } from './types';

const FILES_DIR = path.join( __dirname, 'files' );

// One entry per plugin zip in resources/files/.
export const e2ePlugins: Record< string, PluginZipEntry > = {
	paypalPos: {
		name: 'PayPal Point of Sale',
		slug: 'paypal-point-of-sale',
		zipFilePath: path.join( FILES_DIR, 'paypal-point-of-sale.zip' ),
	},
};

export { FILES_DIR };
