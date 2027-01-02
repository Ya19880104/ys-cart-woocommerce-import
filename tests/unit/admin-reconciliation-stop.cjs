// Execute actual shared API and three run-next consumers with finite API/UI boundaries.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin.js'), 'utf8');
function slice(start, end) {
    assert.equal(source.split(start).length, 2, 'unique source start');
    const first = source.indexOf(start), last = source.indexOf(end, first);
    assert.ok(last > first, 'source end exists');
    return source.slice(first, last);
}
const actual = slice('    const errorTexts =', '    const api =') + slice('    const plainServerText =', '    const backupRefusalReason =')
    + slice('    const api =', '    const pause =')
    + slice('    const runNext = async', '    const showErrors =')
    + 'const wizard = {\n' + slice('        async runJobToEnd(', '        progress(job, item) {') + '\n};\n'
    + 'globalThis.subject = { api, runNext, autoRun, wizard, running: () => autoRunningJobId };';
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
function fixture(receipt, jobStatus = 'running') {
    const calls = [], state = { status:'', kind:'', pauses:0, reloads:0, progress:0 };
    const button = { disabled:false };
    const context = {
        window:{ wp:{ apiFetch:async (request) => {
            calls.push(request);
            if (/\/run-next$/.test(request.path)) {
                if (calls.filter(r => /\/run-next$/.test(r.path)).length > 1) { throw new Error('unexpected retry'); }
                return receipt;
            }
            if (request.path === '/unrelated/route') { return receipt; }
            return {id:41,status:jobStatus,processed_count:1};
        } } },
        apiPath:'/ys-cart-wc-import/v1', autoRunningJobId:null, statusLabels:{},
        setBusy:(node,busy) => { if(node) node.disabled=busy; },
        setStatus:(message,kind='') => { state.status=message; state.kind=kind; },
        loadJobs:async () => { ++state.reloads; },
        getJob:async id => context.window.wp.apiFetch({path:`/ys-cart-wc-import/v1/jobs/${id}`}),
        pause:async () => { ++state.pauses; throw new Error('unexpected pause before retry'); },
        isTerminal:status => ['completed','failed','cancelled'].includes(status),
        progressOf:() => 100,
    };
    vm.createContext(context); vm.runInContext(actual,context);
    context.subject.wizard.progress=() => { ++state.progress; };
    return { subject:context.subject, calls, state, button };
}
(async () => {
    let f=fixture({done:false,status:'reconciliation_required'});
    await f.subject.runNext(41,f.button);
    check(f.calls.length===1 && f.state.status.includes('暫停') && !f.state.status.includes('做完') && !f.button.disabled,
        'manual actual runNext displays a stop instead of completion');
    f=fixture({done:false,status:'reconciliation_required'});
    await f.subject.autoRun(41,f.button);
    check(f.calls.length===1 && f.state.pauses===0 && f.subject.running()===null && !f.button.disabled && f.state.status.includes('暫停'),
        'actual autoRun exits before reading status or retrying after the lock');
    f=fixture({done:false,status:'reconciliation_required'}); let stopped=false;
    try { await f.subject.wizard.runJobToEnd(41,'商品'); } catch(e) { stopped=e.message.includes('暫停'); }
    check(stopped && f.calls.length===1 && f.state.pauses===0 && f.state.progress===0,
        'actual wizard runJobToEnd propagates reconciliation without another row request');
    const rerun='會先重寫同一筆再往下匯入';
    f=fixture({done:false,stopped:true,status:'temperature_retry_required'});
    await f.subject.runNext(41,f.button);
    check(f.calls.length===1 && f.state.status.includes(rerun) && f.state.status.includes('執行下一批') && !f.state.status.includes('做完') && !f.button.disabled,
        'manual runNext shows the temperature rerun instruction instead of completion');
    f=fixture({done:false,stopped:true,status:'temperature_retry_required'});
    await f.subject.autoRun(41,f.button);
    check(f.calls.length===1 && f.state.pauses===0 && f.subject.running()===null && f.state.status.includes(rerun),
        'autoRun stops on the temperature stop instead of looping in the same browser run');
    f=fixture({done:false,stopped:true,status:'temperature_retry_required'}); stopped=false;
    try { await f.subject.wizard.runJobToEnd(41,'商品'); } catch(e) { stopped=e.message.includes(rerun); }
    check(stopped && f.calls.length===1 && f.state.progress===0, 'wizard propagates the temperature stop');
    // A subscription the import gate refused: the batch stops for a manual check of that row of the report, named the way the report words it.
    const held='寫「沒能放進匯入閘門」的那一列';
    f=fixture({done:false,stopped:true,status:'import_gate_hold_rejected'});
    await f.subject.runNext(41,f.button);
    check(f.calls.length===1 && f.state.status.includes(held) && f.state.status.includes('人工核對') && !f.state.status.includes('做完') && !f.button.disabled,
        'manual runNext shows the gate stop and the report row to check instead of completion');
    f=fixture({done:false,stopped:true,status:'import_gate_hold_rejected'});
    await f.subject.autoRun(41,f.button);
    check(f.calls.length===1 && f.state.pauses===0 && f.subject.running()===null && f.state.status.includes(held),
        'autoRun stops on the gate stop instead of running the next batch');
    f=fixture({done:false,stopped:true,status:'import_gate_hold_rejected'}); stopped=false;
    try { await f.subject.wizard.runJobToEnd(41,'訂閱'); } catch(e) { stopped=e.message.includes(held); }
    check(stopped && f.calls.length===1 && f.state.progress===0, 'wizard propagates the gate stop');
    f=fixture({done:false,stopped:true,status:'import_gate_hold_rejected',message:'沒能移到垃圾桶 <b>'});
    await f.subject.runNext(41,f.button);
    check(f.state.status.includes('沒能移到垃圾桶') && !f.state.status.includes('做完'), 'the server text on whether the row reached the trash is shown');
    // The new site's Meian plugin is too old: the order import did not start; the server sentence says to update it first.
    const meian='請先更新美安外掛';
    const meianText='美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。更新後按「執行下一批」接著匯入，這個工作和套件都留著。';
    f=fixture({done:false,stopped:true,status:'meian_update_required',message:meianText});
    await f.subject.runNext(41,f.button);
    check(f.calls.length===1 && f.state.status.includes(meian) && f.state.status.includes('執行下一批') && !f.state.status.includes('做完') && !f.button.disabled,
        'manual runNext shows the Meian update sentence instead of completion');
    f=fixture({done:false,stopped:true,status:'meian_update_required',message:meianText});
    await f.subject.autoRun(41,f.button);
    check(f.calls.length===1 && f.state.pauses===0 && f.subject.running()===null && f.state.status.includes(meian),
        'autoRun stops on the Meian stop instead of asking again and again');
    f=fixture({done:false,stopped:true,status:'meian_update_required'}); stopped=false;
    try { await f.subject.wizard.runJobToEnd(41,'訂單'); } catch(e) { stopped=e.message.includes(meian); }
    check(stopped && f.calls.length===1 && f.state.progress===0, 'wizard propagates the Meian stop (the fixed sentence when the server sent none)');
    // 0.9.2: a stop shows the server's own sentence when it sent one.
    const paused='匯入已暫停：新站沒有回報最後一筆寫進去沒有。';
    f=fixture({done:false,status:'reconciliation_required',message:paused+'（伺服器）'}); await f.subject.runNext(41,f.button);
    check(f.state.status===paused+'（伺服器）' && f.state.kind==='error', 'the reconciliation stop shows what the server said');
    f=fixture({done:false,status:'reconciliation_required'}); await f.subject.runNext(41,f.button);
    check(f.state.status.startsWith(paused) && f.state.status.includes('請到新站看') && f.state.status.includes('「執行下一批」'), 'without one the page says what was not answered and what to do');
    // A batch that failed, or did not run at all, is not "done".
    const failed='這一批處理到一半出錯，這個工作已經停止，不會再往下跑。下一步：再匯一次。';
    f=fixture({status:'failed',message:failed},'failed'); await f.subject.runNext(41,f.button);
    check(f.state.status==='#41 '+failed && f.state.kind==='error' && f.state.reloads===1 && !f.button.disabled, '執行下一批 that failed says so, with the next step, and reloads the list: '+f.state.status);
    f=fixture({done:false,status:'locked',message:'上一批還沒有結束，這次沒有跑。'}); await f.subject.runNext(41,f.button);
    check(f.state.status==='#41 上一批還沒有結束，這次沒有跑。' && f.state.kind==='error', 'another window is running it: nothing ran, and it says so');
    f=fixture({done:true,status:'failed'},'failed'); await f.subject.runNext(41,f.button);
    check(!f.state.status.includes('做完') && f.state.status.includes('「工作紀錄」') && f.state.kind==='error', 'a job that had already stopped is not "done" either');
    f=fixture({done:false,status:'running'}); await f.subject.runNext(41,f.button);
    check(f.state.status==='#41 這一批做完了' && f.state.kind==='ok', 'a batch that ran is done');
    // The wizard shows the sentence of the batch that ended the job, not the one of a batch that did not run.
    f=fixture({status:'failed',message:failed},'failed');
    check((await f.subject.wizard.runJobToEnd(41,'商品')).stop_message===failed, 'the wizard gets the sentence of the batch that failed');
    f=fixture({done:false,status:'locked',message:'上一批還沒有結束，這次沒有跑。'},'failed');
    check((await f.subject.wizard.runJobToEnd(41,'商品')).stop_message==='', 'a batch that did not run says nothing about why the job ended');
    f=fixture({done:true,status:'completed'},'completed'); await f.subject.autoRun(41,f.button);
    check(f.calls.length===2 && f.state.pauses===0 && !f.state.status.includes('暫停'), 'ordinary completion still reaches existing terminal handling');
    f=fixture({status:'reconciliation_required'}); const other=await f.subject.api('/unrelated/route',{method:'POST'});
    check(other.status==='reconciliation_required', 'shared guard leaves unrelated routes unchanged');
    console.log(`Admin reconciliation stop: ${pass} PASS / ${fail} FAIL`);
    process.exitCode=fail?1:0;
})().catch(e=>{ console.error(e); process.exitCode=1; });
