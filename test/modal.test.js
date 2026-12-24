import test from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import path from 'node:path'

const root = path.resolve(import.meta.dirname, '..').replaceAll('\\', '/')

function php(code) {
  return JSON.parse(
    execFileSync(
      'C:/xampp/php/php.exe',
      ['-d', 'extension=gd', '-d', 'memory_limit=512M', '-r', `require ${JSON.stringify(root + '/api/scans/tripo-common.php')}; ${code}`],
      { encoding: 'utf8' }
    )
  )
}

test('capture engine accepts both Tripo and Modal while retiring local engines', () => {
  const result = php(`$out=[];foreach(['tripo','modal','meshroom','realityscan','template',null] as $engine){try{$out[]=tripoCaptureEngine($engine);}catch(Throwable $e){$out[]=$e->getCode();}}echo json_encode($out);`)
  assert.deepEqual(result, ['tripo', 'modal', 410, 410, 400, 400])
})

test('modalEndpointUrl accepts only HTTPS *.modal.run URLs without credentials, ports, or queries', () => {
  const result = php(`$out=[];foreach(['https://demo--kickcraft-hunyuan3d-web.modal.run/','https://demo.modal.run','http://demo.modal.run','https://evil.invalid','https://user:pass@demo.modal.run','https://demo.modal.run:8443','https://demo.modal.run?x=1'] as $u){try{$out[]=modalEndpointUrl($u);}catch(Throwable $e){$out[]=false;}}echo json_encode($out);`)
  assert.deepEqual(result, [
    'https://demo--kickcraft-hunyuan3d-web.modal.run',
    'https://demo.modal.run',
    false,
    false,
    false,
    false,
    false,
  ])
})

test('modalConsent enforces explicit cloud consent and rejects experimental alignment flag', () => {
  const result = php(`$out=[];foreach([[],['confirmCloud'=>false],['confirmCloud'=>true],['confirmCloud'=>true,'experimental'=>true]] as $body){try{modalConsent($body);$out[]=true;}catch(Throwable $e){$out[]=$e->getCode();}}echo json_encode($out);`)
  assert.deepEqual(result, [400, 400, true, 400])
})

test('modalProcess fences duplicate submission, resumes saved call_id, and downloads validated GLB', () => {
  const result = php(`require ${JSON.stringify(root + '/tools/modal.php')};
  $root=sys_get_temp_dir().'/kc-modal-test-'.bin2hex(random_bytes(5));$_ENV['SCAN_STORAGE']=$root;
  $id='33333333-3333-4333-8333-333333333333';$dir=scanJobDir($id);mkdir($dir.'/images',0700,true);
  $photo=imagecreatetruecolor(256,256);imagepng($photo,$dir.'/images/front.png');imagedestroy($photo);
  $image=array_merge(scanImageInfo($dir.'/images/front.png'),['view'=>'front','file'=>'front.png','hash'=>hash_file('sha256',$dir.'/images/front.png')]);
  $job=['id'=>$id,'engine'=>'modal','images'=>[$image],'state'=>'failed','stage'=>'Reconstruction failed'];
  $calls=0;$errors=[];
  $lostRequest=function($method,$path,$body=null,$binary=false)use(&$calls){$calls++;throw new RuntimeException('network drop');};
  for($i=0;$i<2;$i++){try{modalProcess($job,fn($s)=>null,$lostRequest);}catch(Throwable $e){$errors[]=$e->getMessage();}}
  $unknownResume=modalCanResume($job);
  $outUuid='44444444-4444-4444-8444-444444444444';
  tripoWrite($dir.'/modal-task.json',['task_id'=>'fc-modal-123','job_id'=>$outUuid,'status'=>'processing']);
  $knownResume=modalCanResume($job);
  $raw=file_get_contents(${JSON.stringify(root + '/public/models/shoe-soleview-final.glb')});
  $len=unpack('V',substr($raw,12,4))[1];$json=json_decode(substr($raw,20,$len),true);$bin=substr($raw,28+$len);
  $mesh=$json['meshes'][7];$prim=$mesh['primitives'][0];$prim['material']=0;
  $json['materials']=[['name'=>'KCScan_Original','pbrMetallicRoughness'=>['baseColorTexture'=>['index'=>0],'metallicFactor'=>0,'roughnessFactor'=>1]]];
  $json['meshes']=[['name'=>'ModalSurface','primitives'=>[$prim]]];$json['nodes']=[['mesh'=>0]];$json['scenes']=[['nodes'=>[0]]];$json['scene']=0;unset($json['animations'],$json['skins']);
  $text=json_encode($json,JSON_UNESCAPED_SLASHES);$text.=str_repeat(' ',(4-strlen($text)%4)%4);
  $glb='glTF'.pack('VV',2,28+strlen($text)+strlen($bin)).pack('VV',strlen($text),0x4e4f534a).$text.pack('VV',strlen($bin),0x004e4942).$bin;
  $queried=[];
  $resumeReq=function($method,$path,$body=null,$binary=false)use(&$queried,$glb,$outUuid){
   $queried[]=$path;
   if($binary)return $glb;
   return ['status'=>'success','progress'=>100,'job_id'=>$outUuid];
  };
  $info=modalProcess($job,fn($s)=>null,$resumeReq);
  echo json_encode(['calls'=>$calls,'secondError'=>$errors[1],'unknownResume'=>$unknownResume,'knownResume'=>$knownResume,'queried'=>$queried,'triangles'=>$info['triangles'],'previewExists'=>is_file($dir.'/preview.glb')]);
  foreach(glob($dir.'/*') as $f)if(is_file($f))unlink($f);unlink($dir.'/images/front.png');rmdir($dir.'/images');rmdir($dir);rmdir($root);`)
  assert.equal(result.calls, 1)
  assert.match(result.secondError, /automatic resubmission is blocked/)
  assert.equal(result.unknownResume, false)
  assert.equal(result.knownResume, true)
  assert.deepEqual(result.queried, ['/status/fc-modal-123', '/download/44444444-4444-4444-8444-444444444444'])
  assert.ok(result.triangles >= 1000)
  assert.equal(result.previewExists, true)
})

test('client capture helpers pass engine modal and omit Tripo maxCredits on Modal start', async () => {
  const { uploadTripoCapture, startTripoScan } = await import('../src/tripo-capture.js')
  const saved = globalThis.fetch
  const creates = []
  const starts = []
  globalThis.fetch = async (url, options) => {
    if (url.endsWith('create.php')) {
      creates.push(JSON.parse(options.body))
      return Response.json({ job: { id: 'modal-1', engine: 'modal', state: 'uploading', images: [] } })
    }
    if (url.endsWith('upload.php')) {
      return Response.json({ job: { id: 'modal-1', engine: 'modal', state: 'uploading', images: [{ view: 'front' }] } })
    }
    starts.push(JSON.parse(options.body))
    return Response.json({ job: { id: 'modal-1', engine: 'modal', state: 'queued' } })
  }
  try {
    const photo = new File(['photo'], 'front.png', { type: 'image/png' })
    const job = await uploadTripoCapture([{ view: 'front', file: photo }], () => {}, null, 'modal')
    assert.equal(job.engine, 'modal')
    assert.deepEqual(creates, [{ engine: 'modal' }])
    await startTripoScan('modal-1', true, 'modal')
    assert.deepEqual(starts, [{ id: 'modal-1', confirmCloud: true, useMasks: true }])
  } finally {
    globalThis.fetch = saved
  }
})

test('Modal Hunyuan3D Python endpoint passes syntax compilation', () => {
  execFileSync('python', ['-m', 'py_compile', path.join(root, 'tools/modal/hunyuan3d_app.py')], { encoding: 'utf8' })
})

test('Modal TRELLIS Python endpoint passes syntax compilation', () => {
  execFileSync('python', ['-m', 'py_compile', path.join(root, 'tools/modal/trellis_app.py')], { encoding: 'utf8' })
})
