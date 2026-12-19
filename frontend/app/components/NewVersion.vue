<template>
  <div
    v-if="available"
    class="ws-card mb-6 space-y-2 border-success/35 bg-success/10 px-3 py-2.5 sm:px-4"
  >
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
      <div class="flex min-w-0 items-center gap-3" role="status">
        <span
          class="ws-detail-icon border-success/30 bg-success/15 text-success"
          aria-hidden="true"
        >
          <UIcon name="i-lucide-circle-check-big" class="size-4" />
        </span>
        <p class="text-sm font-medium text-highlighted">
          {{ downloading ? 'Downloading update…' : 'WatchState has been updated' }}
        </p>
      </div>

      <div class="ms-auto flex max-w-full flex-wrap justify-end gap-2">
        <UButton to="/changelog" color="neutral" variant="ghost" size="sm" label="View changelog" />
        <UButton
          icon="i-lucide-refresh-cw"
          size="sm"
          :label="failed ? 'Retry download' : 'Reload app'"
          :loading="downloading"
          @click="reload"
        />
      </div>
    </div>
    <UAlert
      v-if="failed"
      color="error"
      variant="soft"
      title="Could not download the update. This tab is still running the current version."
    />
  </div>
</template>

<script setup lang="ts">
import { useRuntimeConfig } from '#app';
import { UAlert, UButton, UIcon } from '#components';
import { useDocumentVisibility, useEventListener, useIntervalFn } from '@vueuse/core';
import { onMounted, onScopeDispose, ref, watch } from 'vue';
import { fetchBuildId, warmBuild } from '~/utils/buildUpdate';

const { app } = useRuntimeConfig();
const visibility = useDocumentVisibility();
const available = ref(false);
const downloading = ref(false);
const failed = ref(false);
let checker: AbortController | undefined;
let download: AbortController | undefined;
let disposed = false;

const base = new URL(app.baseURL, location.origin);
const assets = app.buildAssetsDir.replace(/^\/+|\/+$/g, '');
const directory = new URL(`${assets}/`, base);

async function checkForUpdate() {
  if (
    import.meta.dev ||
    disposed ||
    checker ||
    downloading.value ||
    'visible' !== visibility.value
  ) {
    return;
  }

  const controller = new AbortController();
  checker = controller;
  const timeout = setTimeout(() => controller.abort(), 5000);
  try {
    const build = await fetchBuildId(directory, controller.signal);
    if (!controller.signal.aborted) {
      available.value = app.buildId !== build;
      if (!available.value) {
        failed.value = false;
      }
    }
  } catch {
    // A failed check does not tell us whether an update is available.
  } finally {
    clearTimeout(timeout);
    checker = undefined;
  }
}

async function reload() {
  if (downloading.value) {
    return;
  }

  checker?.abort();
  downloading.value = true;
  failed.value = false;
  const controller = new AbortController();
  download = controller;
  const { signal } = controller;
  const timeout = setTimeout(() => controller.abort(), 15_000);
  const page = new URL(location.href);
  page.hash = '';

  try {
    const build = await fetchBuildId(directory, signal);
    if (app.buildId === build) {
      available.value = false;
      return;
    }

    await warmBuild(page, directory, build, signal);
    if (
      build !== (await fetchBuildId(directory, signal)) ||
      page.href !== location.href.split('#')[0]
    ) {
      throw new Error('The page or build changed during the download.');
    }
    if (!signal.aborted) {
      location.reload();
    }
  } catch {
    if (!disposed) {
      failed.value = true;
    }
  } finally {
    clearTimeout(timeout);
    controller.abort();
    download = undefined;
    downloading.value = false;
  }
}

onMounted(checkForUpdate);
useIntervalFn(checkForUpdate, 60_000);
useEventListener('online', checkForUpdate);
watch(visibility, checkForUpdate);
onScopeDispose(() => {
  disposed = true;
  checker?.abort();
  download?.abort();
});
</script>
