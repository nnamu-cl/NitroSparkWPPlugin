import { useEffect, useState } from 'react';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { fetchInsightsSettings, saveInsightsSettings } from '@/lib/api';

/**
 * Opt-in switch for NitroSpark Insights site analytics. Off by default.
 * Saved through this site's own REST API with the administrator's nonce.
 */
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
		return error ? <p className="text-sm text-red-700">{ error }</p> : null;
	}

	const on = settings.tracking_enabled;

	return (
		<Card className="mb-6">
			<CardHeader>
				<CardTitle>Site analytics (Insights)</CardTitle>
				<CardDescription>
					Count page views, visitors, referrers and campaigns on this site and see which NitroSpark
					articles lead to sales. Privacy first: no cookies, no personal data, IP addresses are never
					stored, and visitors with Do Not Track or Global Privacy Control are not counted. Data stays
					in your WordPress database; NitroSpark only reads daily totals.
				</CardDescription>
			</CardHeader>
			<CardContent className="flex flex-wrap items-center gap-4">
				<Button
					variant={ on ? 'outline' : 'default' }
					disabled={ saving }
					onClick={ () => save({ tracking_enabled: !on }) }
					aria-pressed={ on }
				>
					{ on ? 'Turn analytics off' : 'Turn analytics on' }
				</Button>
				<span className="text-sm">Status: <strong>{ on ? 'On' : 'Off' }</strong></span>
				<label className="text-sm flex items-center gap-2">
					Keep raw page views for
					<select
						value={ settings.retention_days }
						disabled={ saving }
						onChange={ (e) => save({ retention_days: Number(e.target.value) }) }
					>
						{ [7, 30, 90, 180, 365].map((d) => <option key={ d } value={ d }>{ d } days</option>) }
					</select>
				</label>
				{ error && <p className="text-sm text-red-700 w-full">{ error }</p> }
			</CardContent>
		</Card>
	);
}
