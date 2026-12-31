import { useEffect, useState } from 'react';
import { TriangleAlertIcon } from 'lucide-react';
import { Card, CardContent } from '@/components/ui/card';
import { fetchAuthorSetting, saveAuthorSetting } from '@/lib/api';

/**
 * Whose name new articles show: the user who connected the site until another
 * is chosen. 0 is NitroSpark.
 */
export default function AuthorSetting() {
	const [setting, setSetting] = useState(null);
	const [saving, setSaving] = useState(false);
	const [error, setError] = useState('');

	useEffect(() => {
		fetchAuthorSetting().then(setSetting).catch((e) => setError(e.message));
	}, []);

	async function save(author) {
		setSaving(true);
		setError('');
		try {
			setSetting(await saveAuthorSetting(author));
		} catch (e) {
			setError(e.message);
		} finally {
			setSaving(false);
		}
	}

	if (!setting) {
		return error ? <p className="text-sm text-red-700" role="alert">{ error }</p> : null;
	}

	return (
		<Card className="mb-6" data-testid="author-setting">
			<CardContent>
				<div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
					<label htmlFor="ns-author" className="text-sm">Author of new articles</label>
					<select
						id="ns-author"
						className="max-w-full! text-sm"
						value={ setting.lost ? '' : setting.author }
						disabled={ saving }
						onChange={ (e) => save(Number(e.target.value)) }
					>
						{ setting.lost && <option value="" disabled>Choose</option> }
						{ setting.users.map((user) => (
							<option key={ user.id } value={ user.id }>{ user.name }</option>
						)) }
						<option value={ 0 }>NitroSpark</option>
					</select>
				</div>
				{ setting.lost && (
					<p className="mt-3 mb-0 flex items-start gap-2 text-sm text-amber-700" role="status">
						<TriangleAlertIcon className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
						<span className="min-w-0 wrap-anywhere">
							{ setting.lost_name ? `${setting.lost_name} can no longer write posts.` : 'The author was deleted.' }
							{ ' ' }Using NitroSpark.
						</span>
					</p>
				) }
				{ error && <p className="mt-3 mb-0 text-sm text-red-700" role="alert">{ error }</p> }
			</CardContent>
		</Card>
	);
}
