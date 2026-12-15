// @ts-check
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';
import starlightThemeVintage from 'starlight-theme-vintage';
import starlightImageZoom from 'starlight-image-zoom';

/**
 * In `pnpm dev`, screenshots are served from /_image?href=... with a year-long
 * Cache-Control. That URL is the file's path and size, not its content, and a retaken
 * screenshot is usually the same size - so the browser kept showing the old picture after
 * `pnpm screenshots` rewrote it. Dev only: a build names each image by its content hash.
 */
const freshDevImages = {
	name: 'fresh-dev-images',
	hooks: {
		'astro:server:setup': ({ server }) => {
			server.middlewares.use((req, res, next) => {
				if (req.url?.startsWith('/_image')) {
					const setHeader = res.setHeader.bind(res);
					res.setHeader = (name, value) =>
						setHeader(name, name.toLowerCase() === 'cache-control' ? 'no-cache' : value);
				}
				next();
			});
		},
	},
};

// Published by .github/workflows/docs.yml to GitHub Pages, served on the garrison's own
// domain (set under the repo's Settings -> Pages -> Custom domain, with a CNAME record in
// 501scg.org's DNS). It is the root of that domain, so there is no `base`.
export default defineConfig({
	site: 'https://events-guide.501scg.org',

	integrations: [
		freshDevImages,
		starlight({
			title: 'Events Guide',
			description: 'How to use the events system on the Southern Cross Garrison forums.',
			logo: { src: './src/assets/scg-logo.svg', alt: 'Southern Cross Garrison' },
			plugins: [starlightThemeVintage(), starlightImageZoom()],
			customCss: ['./src/styles/custom.css'],
			routeMiddleware: './src/route-data.ts',
			social: [
				{
					icon: 'github',
					label: 'Source code',
					href: 'https://github.com/southern-cross-garrison/mybb-plugin-events',
				},
			],
			editLink: {
				baseUrl: 'https://github.com/southern-cross-garrison/mybb-plugin-events/edit/main/docs/',
			},
			lastUpdated: true,

			// The picture shown when a link to the guide is shared (Facebook, Discord, Slack...).
			// Starlight adds the title, description and URL; this adds the image. Regenerate it
			// from social/og-image.html with `node social/render.mjs`.
			head: [
				// Marks each image once it has loaded (or failed), so custom.css can stop its
				// loading animation. Inline in <head> so the listener exists before any <img> is
				// parsed; load events don't bubble, hence capture.
				{
					tag: 'script',
					content:
						"document.documentElement.classList.add('img-loading');" +
						"['load','error'].forEach(function(t){document.addEventListener(t,function(e){" +
						"if(e.target.tagName==='IMG')e.target.classList.add('loaded')},true)});",
				},
				{
					tag: 'meta',
					attrs: { property: 'og:image', content: 'https://events-guide.501scg.org/og-image.jpg' },
				},
				{ tag: 'meta', attrs: { property: 'og:image:width', content: '1200' } },
				{ tag: 'meta', attrs: { property: 'og:image:height', content: '630' } },
				{
					tag: 'meta',
					attrs: { property: 'og:image:alt', content: 'Southern Cross Garrison Events Guide' },
				},
				{
					tag: 'meta',
					attrs: { name: 'twitter:image', content: 'https://events-guide.501scg.org/og-image.jpg' },
				},
			],

			// One group per audience. Pages inside each folder are listed automatically, ordered
			// by `sidebar.order` in their frontmatter.
			sidebar: [
				{ label: 'Troopers & wranglers', items: [{ autogenerate: { directory: 'members' } }] },
				{ label: 'Event coordinators', items: [{ autogenerate: { directory: 'coordinators' } }] },
				{ label: 'Administrators', items: [{ autogenerate: { directory: 'admins' } }] },
				{
					label: 'Webmasters',
					collapsed: true,
					items: [{ autogenerate: { directory: 'webmasters' } }],
				},
			],
		}),
	],
});
