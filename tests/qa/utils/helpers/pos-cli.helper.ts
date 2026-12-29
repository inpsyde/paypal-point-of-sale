import type {
	VipCli,
	SshCli,
	WpEnvCli,
	LocalhostCli,
	DdevCli,
} from '@inpsyde/playwright-utils/build';

export type AnyCli = VipCli | SshCli | WpEnvCli | LocalhostCli | DdevCli;

// WP-CLI only where REST has no equivalent: the `zettle` commands and the plugin's
// `woocommerce_zettle_settings` option. Use wooCommerceApi for WooCommerce data.
export async function runWpCli(
	cli: AnyCli,
	command: string
): Promise< string > {
	return ( cli as any ).execute( command );
}

// Mirrors Syde\PayPal\PointOfSale\Sync\PriceSyncMode.
export const PriceSyncMode = {
	ENABLED: 'gross',
	DISABLED: 'zero',
} as const;
