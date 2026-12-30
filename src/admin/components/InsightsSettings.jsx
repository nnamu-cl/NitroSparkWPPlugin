import { useEffect, useState } from 'react';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { fetchInsightsSettings, saveInsightsSettings } from '@/lib/api';

/**
 * What the site owner lets NitroSpark read. Everything is off by default.
 * Saved through this site's own REST API with the administrator's nonce.
 */

function Choice({ id, title, children, checked, disabled, onChange }) {
	return (
		<div className="flex items-start justify-between gap-6 py-4 first:pt-0 last:pb-0">
			<div className="space-y-1">
				<label htmlFor={ id } className="text-sm">{ title }</label>
				<p className="m-0 text-sm text-muted-foreground">{ children }</p>
			</div>
			<Switch id={ id } checked={ checked } disabled={ disabled } onCheckedChange={ onChange } />
		</div>
	);
}

export default function InsightsSettings() {
	const [settings, setSettings] = useState(null);
	const [saving, setSaving] = useState(false);
	const [error, setError] = useState('');

	useEffect(() => {
		fetchInsightsSettings().then(setSettings).catch((e) => setError(e.message));
	}, []);

	async function save(changes) {
		setSaving(true);
		setError('');
		try {
			setSettings(await saveInsightsSettings(changes));
		} catch (e) {
			setError(e.message);
		} finally {
			setSaving(false);
		}
	}

	if (!settings) {
		return error ? <p className="text-sm text-red-700" role="alert">{ error }</p> : null;
	}

	return (
		<Card className="mb-6" data-testid="insights-settings">
			<CardHeader>
				<CardTitle>What NitroSpark can read</CardTitle>
				<CardDescription>
					Everything here is off until you turn it on. NitroSpark only gets totals, never details of a
					visitor or a customer.
				</CardDescription>
			</CardHeader>
			<CardContent>
				<div className="divide-y">
					<Choice
						id="ns-page-views"
						title="Count article views"
						checked={ settings.page_views }
						disabled={ saving }
						onChange={ (on) => save({ page_views: on }) }
					>
						Counts visits to your pages without cookies, so NitroSpark can learn which articles people read.
						Bots, signed-in editors and visitors who ask not to be tracked are left out. The counts are kept
						in your own database. If you use a page cache, clear it once after changing this.
					</Choice>

					{ settings.page_views && (
						<div className="flex items-center justify-between gap-6 py-4">
							<label htmlFor="ns-retention" className="text-sm">Delete single page views after</label>
							<select
								id="ns-retention"
								className="text-sm"
								value={ settings.retention_days }
								disabled={ saving }
								onChange={ (e) => save({ retention_days: Number(e.target.value) }) }
							>
								{ [...new Set([7, 30, 90, 180, 365, settings.retention_days])].sort((a, b) => a - b).map((d) => (
									<option key={ d } value={ d }>{ d } days</option>
								)) }
							</select>
						</div>
					) }

					{ (settings.woocommerce_active || settings.sales) && (
						<Choice
							id="ns-sales"
							title="Share shop sales totals"
							checked={ settings.sales }
							disabled={ saving }
							onChange={ (on) => save({ sales: on }) }
						>
							Lets NitroSpark read WooCommerce revenue, order counts, refunds and top products. Customer
							names, emails and addresses are never included.
						</Choice>
					) }

					{ settings.sales && settings.page_views && (
						<Choice
							id="ns-order-attribution"
							title="Link orders to articles"
							checked={ settings.order_attribution }
							disabled={ saving }
							onChange={ (on) => save({ order_attribution: on }) }
						>
							Notes which page and which site brought a buyer in, so you can see which articles lead to orders.
						</Choice>
					) }
				</div>
				{ error && <p className="mt-4 text-sm text-red-700" role="alert">{ error }</p> }
			</CardContent>
		</Card>
	);
}
