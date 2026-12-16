<script setup lang="ts">
import { colorDe, iniciales } from '@/utils';

/** Avatar con iniciales + nombre + texto secundario. */
withDefaults(defineProps<{ nombre?: string | null; sub?: string | null; size?: number; soloAvatar?: boolean; color?: string }>(), { size: 34 });
</script>

<template>
    <div class="person">
        <span class="avatar" :style="{ background: color || colorDe(nombre), width: size + 'px', height: size + 'px', fontSize: Math.round(size / 2.7) + 'px' }">{{ iniciales(nombre) }}</span>
        <div v-if="!soloAvatar" class="txt">
            <b>{{ nombre }}<slot name="tras" /></b>
            <small v-if="sub">{{ sub }}</small>
        </div>
    </div>
</template>
