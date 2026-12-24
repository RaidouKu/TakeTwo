import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { services, addOns, findService, menuRate, productPrice, bookingErrors, queueSummary, transitions, dateKey, workloadByDate } from '../src/take-two.js'

const now = new Date('2026-12-24T08:00:00Z')
const valid = { serviceId: 'cleaning', customerName: 'Test Customer', email: 'test@example.com', phone: '09171234567', shoeDetails: 'White canvas shoes, surface dirt.', pairCount: 1, dropoffDate: '2026-12-26', notes: '' }
test('guest service booking validates contact, service, pair count and actual drop-off dates', () => {
  assert.deepEqual(bookingErrors(valid, now), {})
  for (const [key,value] of Object.entries({ serviceId: 'marketplace', customerName: '', email: 'bad', phone: 'abc12345', shoeDetails: '', pairCount: 0, dropoffDate: '2026-12-23' })) assert.ok(bookingErrors({ ...valid,[key]:value },now)[key], key)
  assert.ok(bookingErrors({ ...valid,dropoffDate:'2027-02-30' },now).dropoffDate)
  assert.ok(bookingErrors({ ...valid,dropoffDate:'2027-06-01' },now).dropoffDate)
  assert.deepEqual(bookingErrors({ ...valid,dropoffDate:'2026-12-24',pairCount:5 },now),{})
  assert.equal(dateKey(new Date('2026-12-23T18:00:00Z')), '2026-12-24')
})
test('staff workload counts actual pairs and excludes completed or cancelled work', () => {
  const rows = [{status:'pending',pairCount:3,dropoffDate:'2026-12-24'},{status:'received',pairCount:2,dropoffDate:'2026-12-24'},{status:'in_progress',pairCount:1,dropoffDate:'2026-12-26'},{status:'ready',pairCount:1,dropoffDate:'2026-12-22'},{status:'completed',pairCount:5,dropoffDate:'2026-12-24'},{status:'cancelled',pairCount:5,dropoffDate:'2026-12-24'}]
  assert.deepEqual(queueSummary(rows,'2026-12-24'),{pending:1,today:5,inProgress:2,ready:1})
  assert.deepEqual(transitions.completed,[])
  assert.deepEqual(transitions.ready,['completed'])
  assert.ok(!transitions.pending.includes('completed'))
  assert.deepEqual(workloadByDate([{serviceId:'cleaning',status:'pending',pairCount:2,dropoffDate:'2026-12-25'},{serviceId:'repair',status:'confirmed',pairCount:1,dropoffDate:'2026-12-25'},{serviceId:'repair',status:'completed',pairCount:5,dropoffDate:'2026-12-25'}],'2026-12-24'),[{date:'2026-12-25',pairs:3,services:{cleaning:2,repair:1}}])
})
test('server validates guest inputs and keeps color and status contracts aligned', () => {
  const result = JSON.parse(execFileSync(process.env.PHP_BIN || 'php',['tools/test-take-two-validation.php'],{encoding:'utf8'}))
  assert.deepEqual(result.services,services.map(s=>s.id))
  assert.deepEqual(result.transitions,transitions)
  assert.ok(result.rejected >= 12)
  assert.ok(result.menuRejected >= 11)
  assert.equal(result.details.price,399)
})
test('client menu keeps exact listed rates and validates option and add-on membership', () => {
  assert.deepEqual(services.flatMap(s=>s.options.map(o=>o.price)),[299,399,999,449,999,1599,2499,499,999])
  assert.deepEqual(addOns.map(a=>a.price),[149,99,59])
  assert.equal(findService('deep-cleaning').id,'cleaning')
  assert.deepEqual(bookingErrors({...valid,serviceOptionId:'deep-clean',addOnIds:['rush-service']},now),{})
  assert.ok(bookingErrors({...valid,serviceOptionId:'boost-sole'},now).serviceOptionId)
  for(const ids of ['rush-service',['rush-service','rush-service'],['fake']]) assert.ok(bookingErrors({...valid,addOnIds:ids},now).addOnIds)
  assert.equal(productPrice(null),'Ask for price')
  assert.equal(productPrice(''),'Ask for price')
  assert.match(productPrice(0),/0\.00/)
  assert.match(menuRate(services[1].options[0]),/From.*449/)
})
test('service guidance labels rules honestly and chooses repair before cosmetic treatment', () => {
  const php = `require 'api/care/common.php'; $_ENV['GEMINI_API_KEY']=''; $_SERVER['REQUEST_METHOD']='POST'; $_SERVER['HTTP_X_REQUESTED_WITH']='KickCraft'; $GLOBALS['__JSON_BODY__']=['kind'=>'service','condition'=>'damage']; require 'api/care/advice.php';`
  const result = JSON.parse(execFileSync(process.env.PHP_BIN || 'php',['-r',php],{encoding:'utf8'}))
  assert.equal(result.source,'rules')
  assert.equal(result.serviceId,'repair')
  assert.match(result.notice,/not configured/)
  assert.match(result.text,/inspect/)
  for (const [condition,serviceId,option] of [['stains','cleaning','deep-clean'],['yellowing','sole-whitening','normal-sole']]) {
    const response = JSON.parse(execFileSync(process.env.PHP_BIN || 'php',['-r',php.replace("'damage'",`'${condition}'`)],{encoding:'utf8'}))
    assert.equal(response.serviceId,serviceId)
    assert.equal(response.serviceOptionId,option)
    assert.equal(response.source,'rules')
  }
})
test('Take Two becomes entry point while legacy source and model stay available', () => {
  assert.match(readFileSync('src/main.js','utf8'), /TakeTwoApp.vue/)
  assert.match(readFileSync('src/components/CareShoePreview.vue','utf8'), /shoe-soleview-final.glb/)
  assert.match(readFileSync('src/TakeTwoApp.vue','utf8'), /crypto\.subtle\.digest/)
  assert.doesNotMatch(readFileSync('api/care/book.php','utf8'), /UPDATE shoes|stock = stock/)
})
