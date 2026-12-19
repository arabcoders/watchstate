import { defineNuxtConfig } from 'nuxt/config';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

const faviconHash = createHash('sha256')
  .update(readFileSync(new URL('./public/favicon.ico', import.meta.url)))
  .digest('hex')
  .slice(0, 12);

const appleIconHash = createHash('sha256')
  .update(readFileSync(new URL('./public/images/logo.png', import.meta.url)))
  .digest('hex')
  .slice(0, 12);

const apiUrl = process.env.NUXT_API_URL?.replace(/\/+$/, '');
const isProd = 'production' === process.env.NODE_ENV;
export default defineNuxtConfig({
  ssr: false,
  sourcemap: isProd ? false : true,
  devtools: { enabled: true },
  devServer: {
    port: 8082,
    host: '0.0.0.0',
  },
  runtimeConfig: {
    public: {
      domain: '/',
      version: '1.0.0',
    },
  },
  colorMode: {
    preference: 'dark',
    fallback: 'dark',
    classSuffix: '',
  },
  icon: {
    provider: 'none',
    fallbackToApi: false,
    clientBundle: {
      scan: {
        globInclude: ['app/**/*.{vue,ts,js}', 'node_modules/@nuxt/ui/dist/shared/ui*.mjs'],
        globExclude: ['dist', 'build', 'coverage', 'test', 'tests', '.*'],
      },
    },
  },
  app: {
    head: {
      meta: [
        { charset: 'utf-8' },
        { name: 'viewport', content: 'width=device-width, initial-scale=1.0, viewport-fit=cover' },
        { name: 'theme-color', content: '#000000' },
      ],
      link: [
        { rel: 'icon', type: 'image/x-icon', href: `/favicon.ico?v=${faviconHash}` },
        {
          rel: 'apple-touch-icon',
          sizes: '1024x1024',
          href: `/apple-touch-icon.${appleIconHash}.png`,
        },
      ],
    },
    buildAssetsDir: 'assets',
    pageTransition: { name: 'page', mode: 'out-in' },
  },
  router: {
    options: {
      linkActiveClass: 'is-selected',
    },
  },
  modules: [
    './modules/guide-icons',
    '@nuxt/ui',
    '@vueuse/nuxt',
    '@nuxt/eslint',
    (_, nuxt) => {
      nuxt.options.app.head.meta ??= [];
      nuxt.options.app.head.meta.push({ name: 'watchstate-build', content: nuxt.options.buildId });
    },
  ],
  nitro: {
    sourceMap: isProd ? false : true,
    prerender: {
      // Prerendering '/' already writes index.html.
      ignore: ['/index.html'],
    },
    devProxy: apiUrl
      ? {
          '/v1/api/': {
            target: `${apiUrl}/v1/api/`,
            changeOrigin: true,
          },
          '/guides/': {
            target: `${apiUrl}/guides/`,
            changeOrigin: true,
          },
        }
      : undefined,
    output: {
      publicDir: isProd ? __dirname + '/exported' : __dirname + '/dist',
    },
    rollupConfig: {
      onLog(level, log, handler) {
        if (
          'warn' === level &&
          'UNUSED_EXTERNAL_IMPORT' === log.code &&
          log.message.includes('@nuxt/nitro-server/dist/h3.mjs') &&
          log.message.includes('/h3/dist/index.mjs')
        ) {
          return;
        }

        handler(level, log);
      },
    },
  },
  css: ['~/assets/css/tailwind.css'],
  telemetry: false,
  compatibilityDate: '2025-08-02',
  experimental: {
    payloadExtraction: 'client',
    checkOutdatedBuildInterval: false,
  },
  vite: {
    optimizeDeps: {
      include: [
        'moment',
        '@microsoft/fetch-event-source',
        '@xterm/addon-fit',
        '@xterm/xterm',
        'vuedraggable', // CJS
        '@vue/devtools-core',
        '@vue/devtools-kit',
        'hls.js',
        'assjs',
        'marked',
        'marked-base-url',
        'marked-alert',
        'marked-gfm-heading-id',
        '@noble/hashes/hmac.js',
        '@noble/hashes/sha2.js',
        'cronstrue',
      ],
    },
    server: {
      allowedHosts: true,
    },
    build: {
      chunkSizeWarningLimit: 750,
      rollupOptions: {
        onwarn(warning, warn) {
          if ('SOURCEMAP_BROKEN' === warning.code || 'PLUGIN_TIMINGS' === warning.code) {
            return;
          }

          warn(warning);
        },
      },
    },
  },
});
