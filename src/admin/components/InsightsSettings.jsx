import { useEffect, useState } from 'react';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { fetchInsightsSettings, saveInsightsSettings } from '@/lib/api';

/**
 * What the site owner lets NitroSpark read, as approved when connecting.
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

	// Names, groups and texts come from the plugin's list of data features (includes/Insights/Features.php).
	const keys = (group) => Object.keys(settings.features).filter((key) => settings.features[key].group === group);
	const choice = (key, title, text) => (
		<Choice
			key={ key }
			id={ `ns-${ key.replace('_', '-') }` }
			title={ title }
			checked={ settings[key] }
			disabled={ saving }
			onChange={ (on) => save({ [key]: on }) }
		>
			{ text }
			{ settings.starting[key] && ` Starts on ${ settings.starting[key] }.` }
			{ settings.on_from_app[key] && ` Switched on in the NitroSpark app on ${ settings.on_from_app[key] }.` }
		</Choice>
	);
	const possible = (key) => {
		if (key === 'raw_events') return settings.page_views;
		if (key === 'order_attribution') return settings.sales && settings.page_views;
		return true;
	};
	const group = (id) => {
		const all = [...keys(id), `future_${ id }`];
		const on = keys(id).some((key) => settings[key]);
		return (
			<section key={ id } className="space-y-3">
				<div className="flex items-center justify-between gap-6">
					<label htmlFor={ `ns-group-${ id }` } className="text-sm font-medium">{ settings.groups[id].name }</label>
					<Switch
						id={ `ns-group-${ id }` }
						checked={ on }
						disabled={ saving }
						onCheckedChange={ (next) => save(Object.fromEntries(all.map((key) => [key, next]))) }
					/>
				</div>
				<div className="divide-y border-l pl-4">
					{ keys(id).filter(possible).map((key) => choice(key, settings.features[key].name, settings.features[key].text)) }
					{ id === 'activity' && settings.page_views && !settings.raw_events && retention }
					{ choice(`future_${ id }`, 'New features', settings.groups[id].future) }
				</div>
			</section>
		);
	};
	const retention = (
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
	);

	return (
		<Card className="mb-6" data-testid="insights-settings">
			<CardHeader>
				<CardTitle>What NitroSpark can read</CardTitle>
				<CardDescription>
					Never names, emails or addresses. Bots, signed-in editors and visitors who ask not to be tracked are
					left out. If you use a page cache, clear it once after a change.
				</CardDescription>
			</CardHeader>
			<CardContent>
				<div className="space-y-8">
					{ group('activity') }
					{ (settings.woocommerce_active || settings.sales) && group('sales') }
				</div>
				{ error && <p className="mt-4 text-sm text-red-700" role="alert">{ error }</p> }
			</CardContent>
		</Card>
	);
}
