/**
 * NitroSpark API Endpoints Registry
 *
 *   NEXTJS    – NitroSpark application (https://app.nitrospark.ai).
 *               Base URL is injected at runtime via window.nitrospark.appUrl
 *               (set by Assets.php from NITROSPARK_APP_URL).
 *               Entries here store PATHS ONLY — prepend appUrl in api.js.
 *
 *   WP_PLUGIN – WordPress REST API registered by this plugin (local).
 *               Full paths stored here (relative to WP root).
 */

// ---------------------------------------------------------------------------
// Base URL constants  (reference / documentation)
// ---------------------------------------------------------------------------

export const BASE_URLS = {
	/** Next.js app — production */
	NEXTJS_PROD: 'https://app.nitrospark.ai',
	/** WordPress REST API base path */
	WP:          '/wp-json/nitrospark/v1',
};

const WP_BASE     = BASE_URLS.WP;

// ---------------------------------------------------------------------------
// Next.js  — paths only (no base URL)
// Combine with window.nitrospark.appUrl at call-time inside api.js
// ---------------------------------------------------------------------------

const NEXTJS = {
	AUTH: {
		/** Initiate OAuth connection flow */
		CONNECT:    '/api/auth/connect',
		/** Revoke connection & clear stored key */
		DISCONNECT: '/api/auth/disconnect',
		/** Callback target after OAuth (handled server-side) */
		CALLBACK:   '/api/auth/callback',
	},

	USER: {
		/** GET / PUT – authenticated user profile */
		ME: '/api/user/me',
	},

	WPC: {
		/** GET – connected user's name & email */
		USER_DATA:       '/api/wpc/user-data',
		/** GET – paginated content library (query params: page, limit) */
		CONTENT_LIBRARY: '/api/wpc/content-library',
	},

	LIBRARY: {
		/** GET  – list all content library entries */
		LIST:    '/api/library',
		/** POST – create a new entry */
		CREATE:  '/api/library',
		/** GET/PUT/DELETE – single entry */
		GET:     (id) => `/api/library/${id}`,
		UPDATE:  (id) => `/api/library/${id}`,
		DELETE:  (id) => `/api/library/${id}`,
		/** POST – publish entry to WordPress */
		PUBLISH: (id) => `/api/library/${id}/publish`,
	},

	SITES: {
		LIST:   '/api/sites',
		CREATE: '/api/sites',
		GET:    (id) => `/api/sites/${id}`,
		DELETE: (id) => `/api/sites/${id}`,
	},

	AUTOGROWTH: {
		LIST:   '/api/autogrowth',
		CREATE: '/api/autogrowth',
		GET:    (id) => `/api/autogrowth/${id}`,
		UPDATE: (id) => `/api/autogrowth/${id}`,
	},
};

// ---------------------------------------------------------------------------
// WordPress Plugin REST API  — full paths (relative to WP root)
// ---------------------------------------------------------------------------

const WP_PLUGIN = {
	AUTH: {
		/** POST – receives auth_key from NitroSpark after OAuth */
		CALLBACK: `${WP_BASE}/callback`,
	},

	POSTS: {
		LIST:   `${WP_BASE}/actions/posts`,
		CREATE: `${WP_BASE}/actions/posts`,
		UPDATE: (id) => `${WP_BASE}/actions/posts/${id}`,
		META:   (id) => `${WP_BASE}/actions/posts/${id}/meta`,
	},

	MEDIA: {
		LIST:   `${WP_BASE}/actions/media`,
		UPLOAD: `${WP_BASE}/actions/media`,
		GET:    (id) => `${WP_BASE}/actions/media/${id}`,
	},

	TAXONOMY: {
		CATEGORIES: `${WP_BASE}/actions/categories`,
		PAGES:      `${WP_BASE}/actions/pages`,
	},

	WOOCOMMERCE: {
		PRODUCTS:           `${WP_BASE}/actions/wc/products`,
		PRODUCT_CATEGORIES: `${WP_BASE}/actions/wc/products/categories`,
	},

	/** GET / POST - whose name new articles show (administrator) */
	AUTHOR: `${WP_BASE}/admin/author`,

	INSIGHTS: {
		/** GET - feature status (X-NitroSpark-Key) */
		STATUS:   `${WP_BASE}/insights/status`,
		/** GET - sales aggregates (X-NitroSpark-Key) */
		SALES:    `${WP_BASE}/insights/sales`,
		/** GET - traffic aggregates (X-NitroSpark-Key) */
		TRAFFIC:  `${WP_BASE}/insights/traffic`,
		/** POST - anonymous page view beacon (public) */
		HIT:      `${WP_BASE}/insights/hit`,
		/** GET / POST - the owner's choices, fixed contract (administrator) */
		CHOICES:  `${WP_BASE}/admin/insights`,
		/** GET / POST - same settings plus the extras on this page (administrator) */
		SETTINGS: `${WP_BASE}/admin/insights/settings`,
	},
};

// ---------------------------------------------------------------------------
// Exports
// ---------------------------------------------------------------------------

export const ENDPOINTS = {
	NEXTJS,
	WP_PLUGIN,
};
