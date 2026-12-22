<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcButton variant="tertiary" @click="load">
		Buscar similares
	</NcButton>
	<ul v-if="hits.length" aria-label="Documentos similares">
		<li v-for="h in hits" :key="h.file_id">
			<a :href="fileUrl(h)">{{ h.title }}</a> {{ h.path }}
		</li>
	</ul>
</template>

<script setup>
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import { api } from '../api.js'
import { fileUrl } from '../lib/links.js'

const props = defineProps({ fileId: { type: Number, required: true } })
const hits = ref([])
const load = async () => { hits.value = (await api.similar(props.fileId)).hits ?? [] }
</script>
