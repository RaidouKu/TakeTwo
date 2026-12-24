import test from 'node:test'
import assert from 'node:assert/strict'
import {execFileSync} from 'node:child_process'
import path from 'node:path'
const root=path.resolve(import.meta.dirname,'..').replaceAll('\\','/')
function php(code){return JSON.parse(execFileSync('C:/xampp/php/php.exe',['-r',`require ${JSON.stringify(root+'/api/templates/common.php')}; ${code}`],{encoding:'utf8'}))}
test('template reuse requires approved entry and an active approved creator',()=>{
 const result=php(`$base=['status'=>'approved','creator_status'=>'approved','creator_deleted'=>null,'creator_removed'=>0];$out=[templateAvailable($base)];foreach([['status','pending'],['status','rejected'],['creator_status','suspended'],['creator_status','pending'],['creator_deleted','2026-10-13'],['creator_removed',1]] as [$key,$value])$out[]=templateAvailable(array_replace($base,[$key=>$value]));echo json_encode($out);`)
 assert.deepEqual(result,[true,false,false,false,false,false,false])
})
test('template snapshots may only read matching local public assets',()=>{
 const result=php(`$out=[];foreach([['/models/shoe-soleview-final.glb','glb'],['/../api/config.php','php'],['https://example.com/model.glb','glb'],['/models/shoe-soleview-final.glb','png'],['/models/missing.glb','glb']] as [$file,$extension]){try{templateFile($file,$extension);$out[]=true;}catch(Throwable $e){$out[]=false;}}echo json_encode($out);`)
 assert.deepEqual(result,[true,false,false,false,false])
})
test('legacy template assets expose inactive charm fields without reading charm files',()=>{
 const result=php(`$row=['asset'=>json_encode(['glbPath'=>'/models/legacy.glb','charmsEnabled'=>true,'charmOffset'=>'1 2 3','charmScale'=>'2 2 2','charmDir'=>'/models/missing-charms/']),'id'=>'legacy','name'=>'Legacy','description'=>'Old template','store_name'=>'Studio','creator_user_id'=>1,'status'=>'approved','review_note'=>'','source_scan_id'=>null,'creator_status'=>'approved','creator_deleted'=>null,'creator_removed'=>0];echo json_encode(templatePublic($row));`)
 assert.equal(result.glbPath,'/models/legacy.glb')
 assert.equal(result.charmsEnabled,false)
 assert.equal(result.charmOffset,null)
 assert.equal(result.charmScale,'1 1 1')
 assert.equal(result.charmDir,null)
 assert.equal(result.canReuse,true)
})
