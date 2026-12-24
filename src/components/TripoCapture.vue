<script setup>
import { Button } from './ui/button'
import ConfirmModal from './ConfirmModal.vue'
import {ref,computed,watch,onBeforeUnmount} from 'vue'
import {validateCaptureFile,fetchScanJob} from '../scan-capture.js'
import {uploadTripoCapture,startTripoScan} from '../tripo-capture.js'
const props=defineProps({
 job:{type:Object,default:null},
 disabled:Boolean,
 available:Boolean,
 tripoAvailable:{type:Boolean,default:false},
 modalAvailable:{type:Boolean,default:false},
 maskAvailable:Boolean
})
const emit=defineEmits(['saved','queued','busy','reset','mask'])
const selected=ref({}),error=ref(''),progress=ref(''),confirming=ref(false),useMasks=ref(false),selectedEngine=ref('tripo')
const views=[{id:'front',label:'Front / three-quarter'},{id:'left',label:'Left side'},{id:'back',label:'Heel / back'},{id:'right',label:'Right side'}]
const saved=computed(()=>Object.fromEntries((props.job?.images || []).map(image=>[image.view,image])))
const hasFiles=computed(()=>Object.keys(selected.value).length>0)
const resumed=computed(()=>props.job?.taskSaved===true || props.job?.tripoTaskSaved===true)
const hasMasks=computed(()=>props.job?.images?.some(image=>image.maskUrl))
const masksReady=computed(()=>!useMasks.value || (props.job?.images?.length>0 && props.job.images.every(image=>image.maskUrl && image.maskReviewed)))
const activeEngine=computed(()=>props.job?.engine || selectedEngine.value)
const tripoReady=computed(()=>props.tripoAvailable || (props.available && !props.modalAvailable))
const activeAvailable=computed(()=>activeEngine.value==='modal'?props.modalAvailable:tripoReady.value)
watch(()=>[props.job?.id,props.job?.engine,props.tripoAvailable,props.modalAvailable],()=>{
 if(props.job?.engine==='tripo' || props.job?.engine==='modal')selectedEngine.value=props.job.engine
 else if(!tripoReady.value && props.modalAvailable)selectedEngine.value='modal'
 else selectedEngine.value='tripo'
},{immediate:true})
watch(()=>[props.job?.id,props.job?.taskSaved,props.job?.tripoTaskSaved,props.job?.images?.map(image=>image.maskUrl).join('|')],()=>{
 const savedUseMasks=props.job?.useMasks ?? props.job?.tripoUseMasks
 useMasks.value=resumed.value?savedUseMasks===true:!!hasMasks.value;confirming.value=false
},{immediate:true})
async function choose(event,view) {
 const file=event.target.files?.[0];event.target.value='';if(!file)return
 emit('busy',true);error.value='';const url=URL.createObjectURL(file)
 try {
  const image=new Image();image.src=url;await image.decode()
  const message=validateCaptureFile(file,{width:image.naturalWidth,height:image.naturalHeight})
  if(message)throw new Error(message)
  if(Math.min(image.naturalWidth,image.naturalHeight)<256)throw new Error('Choose a photo at least 256 pixels on each side.')
  if(selected.value[view])URL.revokeObjectURL(selected.value[view].url)
  selected.value[view]={file,url}
 }catch(cause){URL.revokeObjectURL(url);error.value=cause.message}finally{emit('busy',false)}
}
async function upload() {
 emit('busy',true);error.value=''
 try {
  const entries=views.filter(view=>selected.value[view.id]&&!saved.value[view.id]).map(view=>({view:view.id,file:selected.value[view.id].file}))
  await uploadTripoCapture(entries,(job,done,total)=>{emit('saved',job);progress.value=`Saved ${done} of ${total} photos locally`},props.job,activeEngine.value)
  for(const item of Object.values(selected.value))URL.revokeObjectURL(item.url)
  selected.value={}
 }catch(cause){error.value=cause.message;if(cause.jobId)try{emit('saved',await fetchScanJob(cause.jobId))}catch{}}
 finally{emit('busy',false)}
}
async function generate() {
 const engine=props.job?.engine || 'tripo'
 const ready=engine==='modal'?props.modalAvailable:(props.tripoAvailable || (props.available && !props.modalAvailable))
 if(!confirming.value || props.disabled || !ready || !props.job?.id || !saved.value.front || !masksReady.value || hasFiles.value)return
 confirming.value=false
 emit('busy',true);error.value=''
 try{emit('queued',await startTripoScan(props.job.id,useMasks.value,engine))}catch(cause){error.value=cause.message}finally{emit('busy',false)}
}
onBeforeUnmount(()=>{for(const item of Object.values(selected.value))URL.revokeObjectURL(item.url)})
</script>
<template>
 <div class="tripo-capture">
  <p>Create a textured 3D shoe from one clear photo or up to four labeled views. Use your own original design and compare every angle with your photos; unseen details may differ.</p>
  <fieldset v-if="!job" class="provider-group" :disabled="disabled">
   <legend>AI generation provider</legend>
   <div class="provider-options">
    <label class="provider-option" :class="{active:selectedEngine==='tripo',unavailable:!tripoReady}">
     <input v-model="selectedEngine" type="radio" name="scan-provider" value="tripo" :disabled="!tripoReady || disabled">
     <span><strong>Tripo V3</strong><small>{{tripoReady?'Standard cloud model · single or 4-view':'Not configured in api/.env'}}</small></span>
    </label>
    <label class="provider-option" :class="{active:selectedEngine==='modal',unavailable:!modalAvailable}">
     <input v-model="selectedEngine" type="radio" name="scan-provider" value="modal" :disabled="!modalAvailable || disabled">
     <span><strong>Modal · Hunyuan3D</strong><small>{{modalAvailable?'Serverless GPU · single or 4-view':'Deploy Modal endpoint & set MODAL_ENV_FILE'}}</small></span>
    </label>
   </div>
  </fieldset>
  <p v-else class="provider-badge">Selected provider: <strong>{{activeEngine==='modal'?'Modal · Hunyuan3D':'Tripo V3'}}</strong></p>
  <p v-if="!available" role="alert">Photo generation is unavailable. Ask the owner to configure a photo-generation service and local worker.</p>
  <p v-if="error" role="alert" class="capture-error">{{error}}</p>
  <p v-if="job?.error" role="alert" class="capture-error">{{job.error}}</p>
  <fieldset v-if="!job || job.state==='uploading'" :disabled="disabled || !activeAvailable">
   <legend>Reference photos</legend>
   <p>Use sharp JPG/PNG photos, 256 pixels or more on each side, up to 10 MB each. Photograph the same stationary shoe with consistent lighting and a simple background. Save photos first, then optionally remove backgrounds together and review the cutouts.</p>
   <div class="view-grid"><label v-for="view in views" :key="view.id">{{view.label}}
    <img v-if="saved[view.id] || selected[view.id]" :src="saved[view.id]?.previewUrl || selected[view.id].url" :alt="view.label">
    <span v-if="saved[view.id]">Saved locally</span>
    <input v-else type="file" accept="image/jpeg,image/png" :aria-label="view.label" @change="choose($event,view.id)">
   </label></div>
   <Button variant="outline" type="button" :disabled="!hasFiles || (!saved.front && !selected.front)" @click="upload">Save reference photos</Button>
  </fieldset>
  <section v-if="job?.state==='uploading' && job.imageCount" class="background-tools" aria-label="Background removal">
   <h4>Background cleanup</h4>
   <p>Remove backgrounds locally before sending photos to the external cloud service. Reviewed masks are kept; check laces, toe and sole edges carefully.</p>
   <Button variant="outline" type="button" :disabled="disabled || hasFiles || !maskAvailable || job.maskCount===job.imageCount" @click="confirming=false;emit('mask')">Remove backgrounds</Button>
   <p v-if="!maskAvailable">Background removal is unavailable. Use the original photos or configure the existing local masking worker.</p>
   <label v-if="hasMasks" class="cloud-consent"><input v-model="useMasks" type="checkbox" :disabled="disabled" @change="confirming=false">Use background-removed photos for generation</label>
   <p v-if="hasMasks" role="status">{{useMasks?'Review and save every cutout before generation.':'Original photos will be sent. Saved masks remain available.'}} {{job.maskCount}} of {{job.imageCount}} masks reviewed.</p>
   <slot v-if="hasMasks" name="masks"></slot>
  </section>
  <p v-if="progress" role="status">{{progress}}</p>
  <template v-if="job && (job.state==='uploading' || job.canRetry)">
   <p v-if="resumed">Continue processing your saved model.</p>
   <Button variant="outline" type="button" :disabled="disabled || !activeAvailable || hasFiles || !saved.front || !masksReady" @click="confirming=true">{{disabled?'Working…':resumed?'Resume saved generation':'Generate shoe'}}</Button>
  </template>
  <p v-if="useMasks && !masksReady" role="status">Generation stays disabled until every background-removed photo is reviewed. Uncheck the option to use originals instead.</p>
  <Button variant="outline" v-if="job" type="button" :disabled="disabled" @click="emit('reset')">Start new capture</Button>
  <ConfirmModal :show="confirming" :title="resumed?'Resume saved generation?':'Create 3D model?'" :message="resumed?'Continue your saved task and download its result from '+(activeEngine==='modal'?'Modal Hunyuan3D':'Tripo V3')+'.':'Upload your reference photos to '+(activeEngine==='modal'?'the Modal Hunyuan3D endpoint':'the cloud service')+' to create a 3D shoe model?'" :confirm-text="resumed?'Resume generation':'Create model'" cancel-text="Keep editing" @confirm="generate" @cancel="confirming=false" />
 </div>
</template>
<style scoped>
.tripo-capture{display:grid;gap:16px}.provider-options{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.provider-option{display:flex;align-items:start;gap:10px;border:1px solid #ccc;padding:12px;cursor:pointer}.provider-option.active{border-color:#b94d27;background:#fff8f5}.provider-option.unavailable{opacity:.55;cursor:not-allowed}.provider-option span{display:grid;gap:4px}.provider-option small{color:#555;font-size:12px}.provider-badge{margin:0}.background-tools{display:grid;gap:12px;border-top:1px solid #ccc;padding-top:16px}.background-tools h4{font-weight:700}.view-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.view-grid label{display:grid;gap:8px;align-content:start}.view-grid img{width:100%;height:150px;object-fit:contain;background:#f4f5f3}.cloud-consent{display:flex;align-items:start;gap:10px}fieldset{border:1px solid #ccc;padding:16px}button:not([data-slot]){border:1px solid #8c918a;padding:10px 14px;background:white;color:#202220;justify-self:start}button:not([data-slot]):disabled{opacity:.45;cursor:not-allowed}button:not([data-slot]):focus-visible,input:focus-visible{outline:2px solid #b94d27;outline-offset:2px}.capture-error{color:#a92d17;background:#fff0eb;padding:12px}@media(max-width:600px){.view-grid,.provider-options{grid-template-columns:1fr}}
</style>
