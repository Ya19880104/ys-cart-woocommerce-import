(function () {
    const root = document.getElementById('ys-cwci-app');
    if (!root || !window.wp || !window.wp.apiFetch || !window.ysCwciAdmin) {
        return;
    }

    window.wp.apiFetch.use(window.wp.apiFetch.createNonceMiddleware(window.ysCwciAdmin.nonce));

    const apiPath = String(window.ysCwciAdmin.apiPath || '').replace(/\/+$/, '');
    const restUrl = String(window.ysCwciAdmin.restUrl || '').replace(/\/+$/, '');
    if (!apiPath || !restUrl) {
        return;
    }

    const jobs = root.querySelector('[data-ys-cwci-jobs]');
    const statusText = root.querySelector('[data-ys-cwci-status-text]');
    const toasts = root.querySelector('[data-ys-cwci-toasts]');
    // 0.8.0：SQL 備份不落地（直接下載、上傳還原）＋搬站檔案存放位置
    const restoreForm = root.querySelector('[data-ys-cwci-restore]');
    const restoreResult = root.querySelector('[data-ys-cwci-restore-result]');
    const storageBody = root.querySelector('[data-ys-cwci-storage-body]');
    const storageSum = root.querySelector('[data-ys-cwci-storage-sum]');
    const logBody = root.querySelector('[data-ys-cwci-log-body]');
    const logSum = root.querySelector('[data-ys-cwci-log-sum]');
    // 直接打開的 REST 網址（下載）。永久連結用「一般」格式的網站，restUrl 已經帶 ?rest_route=，後面的參數要用 & 接；
    // 再接一個 ? 會被當成路由的一部分，變成找不到網頁（404）。
    const restLink = (path) => {
        const url = `${restUrl}${path}`;
        return `${url}${url.includes('?') ? '&' : '?'}_wpnonce=${encodeURIComponent(window.ysCwciAdmin.nonce)}`;
    };
    const backupDownloadUrl = restLink('/backups/download');
    let backupDownloadedThisPage = false;

    let autoRunningJobId = null;

    const entityLabels = {
        customers: '客戶',
        products: '商品',
        orders: '訂單',
        subscriptions: '訂閱',
        coupons: '優惠券',
        payment_tokens: '已存的信用卡',
        all: '全部',
        field_summary: '匯入摘要'
    };

    /* 客戶、訂單匯出：帶上「會員生日的欄位」（逗號分開）；訂單、訂閱匯出：帶上「超商門市的欄位」（一行一組）；優惠券匯出：帶上不打包的代碼。
       格式都由伺服器端再過濾；其他類型不帶。 */
    const exportOptions = (entity) => {
        const input = root.querySelector('[data-ys-cwci-birthday-keys]');
        const keys = input ? String(input.value || '').split(',').map((key) => key.trim()).filter(Boolean) : [];
        const storeInput = root.querySelector('[data-ys-cwci-store-sources]');
        const sources = storeInput ? String(storeInput.value || '').split(/\r?\n/).map((line) => line.trim()).filter(Boolean) : [];
        const options = {};
        if ((entity === 'customers' || entity === 'orders') && keys.length) { options.birthday_meta_keys = keys; }
        if ((entity === 'orders' || entity === 'subscriptions') && sources.length) { options.pickup_store_sources = sources; }
        const couponInput = root.querySelector('[data-ys-cwci-coupon-exclude]');
        const codes = couponInput ? String(couponInput.value || '').split(',').map((code) => code.trim()).filter(Boolean) : [];
        if (entity === 'coupons' && codes.length) { options.exclude_codes = codes; }
        const keysOf = (selector) => String(root.querySelector(selector)?.value || '').split(',').map((key) => key.trim()).filter(Boolean);
        const tierKeys = keysOf('[data-ys-cwci-tier-keys]');
        const tierExpiryKeys = keysOf('[data-ys-cwci-tier-expiry-keys]');
        if (entity === 'customers' && tierKeys.length) { options.tier_meta_keys = tierKeys; }
        if (entity === 'customers' && tierExpiryKeys.length) { options.tier_expiry_meta_keys = tierExpiryKeys; }
        return options;
    };

    const typeLabels = {
        export: '打包',
        import: '匯入',
        direct: '搬家',
        job: '工作'
    };

    const statusLabels = {
        pending: '等待中',
        running: '執行中',
        completed: '完成',
        failed: '失敗',
        cancelled: '已取消'
    };

    const escapeHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    /* 右下角的提示：成功 3 秒後消失；失敗要自己關，才看得完原因。 */
    const toast = (message, kind) => {
        if (!toasts || !message) {
            return;
        }
        const failed = kind === 'error';
        const node = document.createElement('div');
        node.className = `ysca-toast ${failed ? 'ysca-toast--danger' : 'ysca-toast--success'}`;
        node.setAttribute('role', failed ? 'alert' : 'status');
        node.innerHTML = `<span class="dashicons ${failed ? 'dashicons-warning' : 'dashicons-yes-alt'}" aria-hidden="true"></span>`
            + `<span>${escapeHtml(message)}</span>`
            + '<button type="button" class="ysca-toast__close" data-ys-cwci-toast-close aria-label="關閉這則訊息"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>';
        if (failed) {
            toasts.querySelectorAll('.ysca-toast--danger').forEach((old) => old.remove());
        }
        toasts.appendChild(node);
        if (!failed) {
            window.setTimeout(() => node.remove(), 3000);
        }
    };

    /* 沒給種類：只念給讀屏聽（畫面上的原位已經看得到）；ok／error：右下角的提示。 */
    const setStatus = (message, kind) => {
        if (kind) {
            toast(message, kind);
            return;
        }
        if (statusText) {
            statusText.textContent = message;
        }
    };

    const setBusy = (button, busy) => {
        if (!button) {
            return;
        }
        button.disabled = busy;
        button.classList.toggle('is-loading', busy);
        button.setAttribute('aria-busy', busy ? 'true' : 'false');
    };

    /* 伺服器的錯誤換成店家看得懂的話；沒有列到的照伺服器的句子，前面的代號拿掉。 */
    const errorTexts = {
        fetch_error: '連不上網站，請確認網路後再按一次。',
        invalid_json: '網站回了看不懂的內容，可能是主機出錯。請再按一次，還是一樣就請主機商看錯誤紀錄。',
        rest_cookie_invalid_nonce: '這一頁開太久了，請重新整理頁面再繼續。',
        rest_forbidden: '這個帳號不能匯入，請用網站管理員登入。',
        ys_cwci_no_package: '檔案沒有傳上來，可能超過主機的上傳大小限制。請主機商調高限制，或在舊站分類打包。',
        ys_cwci_upload_failed: '檔案沒有傳上來，可能超過主機的上傳大小限制。請主機商調高限制，或在舊站分類打包。',
        ys_cwci_invalid_package: '要選打包好的 .zip 檔。',
        ys_cwci_invalid_manifest: '這不是這支外掛打包的檔案，請回舊站重新打包。',
        ys_cwci_source_fingerprint_conflict: '這個網站匯入過另一個來源的資料，所以先停下來。按「再試一次」，會問你要不要另外匯入這個來源。'
    };
    const errorText = (error, fallback) => {
        // 工作跑到一半停下的說明沒有另外的代碼，寫在句子最前面（「代碼：說明」）。
        const lead = /^([a-z][a-z0-9_]+)：/.exec(String(error?.message || ''))?.[1] || '';
        const known = errorTexts[String(error?.code || '')] || errorTexts[`ys_cwci_${lead}`];
        if (known) {
            return known;
        }
        return plainServerText(error?.message || '').replace(/^[a-z][a-z0-9_]+：/, '') || fallback || '沒有做完，請再按一次。';
    };

    const api = async (path, options = {}) => {
        const result = await window.wp.apiFetch({ path, ...options });
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'reconciliation_required') {
            // 新站沒有回報最後一筆寫進去沒有：停在這裡，不自動接著跑。
            const detail = typeof result.message === 'string' ? result.message : '';
            throw new Error(detail || '匯入已暫停：新站沒有回報最後一筆寫進去沒有。請到新站看最後匯入的那一筆，等一分鐘再按「執行下一批」接著匯入。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'temperature_retry_required') {
            // 溫層寫入結果未證實：不在同一輪自動接著跑，請管理者再按一次（新的請求＝新程序）。
            throw new Error('新站沒有回報冷藏冷凍的設定寫進去沒有，這一批已停下。請按「執行下一批」，會先重寫同一筆再往下匯入。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'meian_update_required') {
            // 新站的美安外掛太舊：訂單匯入沒有開工（還沒改任何訂單），不自動接著跑。工作與套件都留著。
            const detail = typeof result.message === 'string' ? result.message : '';
            throw new Error(detail || '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。更新後按「執行下一批」接著匯入。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'import_gate_hold_rejected') {
            // 訂閱沒進匯入閘門：這一批停下交人工核對，不自動接著跑。伺服器的說明寫了那一筆有沒有移到垃圾桶。
            const detail = typeof result.message === 'string' ? result.message : '';
            throw new Error(detail || '有訂閱沒能放進匯入閘門，這一批已停下。請看匯入報告裡寫「沒能放進匯入閘門」的那一列人工核對，再按「執行下一批」從下一列繼續。');
        }
        return result;
    };
    const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const isTerminal = (status) => ['completed', 'failed', 'cancelled'].includes(String(status || ''));
    const canRun = (status) => !isTerminal(status);

    const formatBytes = (bytes) => {
        const value = Number(bytes || 0);
        if (value < 1024) {
            return `${value} B`;
        }
        if (value < 1024 * 1024) {
            return `${(value / 1024).toFixed(1)} KB`;
        }
        return `${(value / 1024 / 1024).toFixed(1)} MB`;
    };

    const formatCount = (value) => Number(value || 0).toLocaleString('en-US');

    /* 打包時間（世界時間）換成這台電腦的時間。 */
    const formatTime = (value) => {
        const time = new Date(String(value || ''));
        if (Number.isNaN(time.getTime())) {
            return '';
        }
        const two = (part) => String(part).padStart(2, '0');
        return `${time.getFullYear()}-${two(time.getMonth() + 1)}-${two(time.getDate())} ${two(time.getHours())}:${two(time.getMinutes())}`;
    };

    const progressOf = (job) => {
        const total = Number(job.total_count || 0);
        const processed = Number(job.processed_count || 0);
        if (total > 0) {
            return Math.max(0, Math.min(100, Math.round((processed / total) * 100)));
        }
        if (job.status === 'completed') {
            return 100;
        }
        return processed > 0 ? 65 : 0;
    };

    const renderCapabilities = (data) => {
        if (flow) {
            flow.setCaps(data || {});
        }
    };

    const loadCapabilities = () => api(`${apiPath}/capabilities`)
        .then((data) => {
            renderCapabilities(data);
            return data;
        });

    const renderEmptyJobs = () => {
        jobs.innerHTML = `
            <div class="ys-cwci-empty">
                <strong>還沒有工作</strong>
                <span>打包或匯入之後，每一類的進度和報告會列在這裡。</span>
            </div>
        `;
    };

    const safeParse = (raw) => {
        try { const v = JSON.parse(String(raw || '')); return (v && typeof v === 'object') ? v : null; } catch (e) { return null; }
    };

    // 客戶打包完，「已處理」比「成功」多的那幾筆是刻意不打包的帳號（CustomerExporter::skipReason()）：寫明是哪幾位（舊站會員編號）、為什麼，不然看起來像漏了顧客。
    // 一位有幾個角色時每個角色各記一次，所以人數用兩個數字相減；編號由伺服器每位記一次，舊版打包的工作沒有編號，只寫種類。
    const LEFT_OUT = [
        [['can_manage_site', 'can_manage_shop'], '能管理網站或商店的帳號（管理員、商店經理等）'],
        [['no_role_no_history'], '沒有角色也沒有訂單或訂閱的帳號'],
        [['role_not_selected'], '不在這次選的角色裡的帳號']
    ];
    const leftOutIds = (codes, sets) => {
        const own = codes.map((code) => sets[code]).filter(Boolean);
        const ids = own.flatMap((set) => (Array.isArray(set.ids) ? set.ids : [])).map(Number).filter((id) => id > 0).sort((a, b) => a - b);
        const more = own.reduce((sum, set) => sum + Number(set.more || 0), 0);
        return ids.length ? `，舊站會員編號 ${ids.join('、')}${more ? `，另有 ${more} 位沒列` : ''}` : '';
    };
    const leftOutText = (job) => {
        const count = Number(job.processed_count || 0) - Number(job.success_count || 0);
        if (job.type !== 'export' || job.entity !== 'customers' || !isTerminal(String(job.status)) || count < 1) { return ''; }
        const cursor = safeParse(job.cursor_json) || {};
        const roles = Object.values(cursor.roles || {});
        const kinds = LEFT_OUT.filter(([codes]) => roles.some((set) => codes.some((code) => Number((set || {})[code] || 0) > 0)))
            .map(([codes, label]) => label + leftOutIds(codes, cursor.left_out || {}));
        return kinds.length ? `沒有打包的 ${count} 筆：${kinds.join(cursor.left_out ? '；' : '、')}。這種帳號不搬到新站。` : '';
    };

    // 上一次畫出的工作列表（JSON）。列表每 15 秒重新讀一次：資料沒變就不重畫。
    let renderedJobs = '';
    // 先列最近 10 筆，其他的按了才出現。
    const JOBS_SHOWN = 10;
    let showAllJobs = false;
    const jobBadges = { completed: 'success', running: 'info', pending: 'neutral', failed: 'danger', cancelled: 'neutral' };
    const isDryRun = (job) => job.type === 'import' && /"dry_run":(true|1|"1")/.test(String(job.options_json || ''));
    const renderJobs = (items) => {
        const list = Array.isArray(items) ? items : [];
        const signature = JSON.stringify(list);
        // 資料沒變、列表也還在：不重畫，按鈕不會被換掉，打開的匯入報告與頁面位置都不動。
        if (signature === renderedJobs && jobs.querySelector('[data-job-id], .ys-cwci-empty')) {
            return;
        }
        renderedJobs = signature;
        if (!list.length) {
            renderEmptyJobs();
            return;
        }

        // 有變才重畫；打開著的匯入報告（內容與頁數）原樣放回去，頁面高度不變、不會跳。
        const openReports = new Map();
        jobs.querySelectorAll('[data-ys-cwci-job-details]').forEach((panel) => {
            if (!panel.hidden && panel.innerHTML !== '') {
                openReports.set(Number(panel.getAttribute('data-ys-cwci-job-details')), panel.innerHTML);
            }
        });

        jobs.innerHTML = list.map((job, index) => {
            const status = String(job.status || 'pending');
            const entity = entityLabels[job.entity] || '其他資料';
            const type = typeLabels[job.type] || '工作';
            const processed = Number(job.processed_count || 0);
            const total = Number(job.total_count || 0);
            const success = Number(job.success_count || 0);
            const errors = Number(job.error_count || 0);
            const active = !isTerminal(status);
            const dryRun = isDryRun(job);
            // 匯入做完時伺服器給的一句話（優惠券：幾張新建、幾張停用，或新站版本太舊沒有匯入；信用卡：建了、沿用、擋下幾張）。
            const note = String((safeParse(job.cursor_json) || {}).note || '') || leftOutText(job);
            const name = dryRun ? `檢查${entity}` : `${type}${entity}`;
            const updated = String(job.updated_at_shown || job.updated_at || '').slice(0, 16);
            const small = 'type="button" class="ysca-btn ysca-btn--sm"';
            // 0.8.0：伺服器只回 package_available（不回路徑）；套件過期刪除後就不顯示下載
            const download = job.type === 'export' && job.package_available
                ? `<a class="ysca-btn ysca-btn--sm" href="${escapeHtml(restLink(`/jobs/${Number(job.id)}/download`))}">下載</a>`
                : '';
            // 做完的匯入工作一律看得到匯入報告（欄位摘要：已匯入、略過與原因），沒有錯誤也一樣。
            const hasReport = job.type === 'import' && isTerminal(status);
            // 打包失敗的工作沒有逐筆的錯誤，原因只在工作那一列：也要看得到、下載得到。
            const errorButton = errors > 0 || hasReport || status === 'failed'
                ? `<button ${small} data-ys-cwci-errors="${Number(job.id)}">${hasReport ? '匯入報告' : '錯誤'}</button>`
                : '';
            const runButtons = active
                ? `<button ${small} data-ys-cwci-run="${Number(job.id)}">執行下一批</button>
                    <button ${small} data-ys-cwci-auto-run="${Number(job.id)}">自動執行</button>`
                : '';
            const counts = active
                ? `已處理 ${processed}${total > 0 ? `／${total}` : ''} 筆`
                : (dryRun ? `檢查 ${processed} 筆、可以匯 ${success} 筆，沒有寫入` : `已處理 ${processed} 筆、成功 ${success} 筆`);

            return `
                <article class="ys-cwci-job" data-job-id="${Number(job.id)}" data-ys-cwci-row${index >= JOBS_SHOWN && !showAllJobs ? ' hidden' : ''}>
                    <div class="ys-cwci-job__name">
                        <strong>${escapeHtml(name)}</strong>
                        <span class="ys-cwci-muted">#${Number(job.id)}</span>
                        <span class="ysca-badge ysca-badge--${jobBadges[status] || 'neutral'}">${escapeHtml(statusLabels[status] || '狀態讀不到')}</span>
                    </div>
                    <div class="ys-cwci-job__meta">
                        <span>${counts}</span>
                        ${errors > 0 ? `<span class="ys-cwci-bad">有問題 ${errors} 筆</span>` : ''}
                        ${updated ? `<span>更新於 ${escapeHtml(updated)}</span>` : ''}
                    </div>
                    <div class="ys-cwci-job__actions">${download}${errorButton}${runButtons}</div>
                    ${note ? `<p class="ys-cwci-text ys-cwci-job__note">${escapeHtml(note)}</p>` : ''}
                    ${active ? `<progress class="ys-cwci-bar" max="100" value="${progressOf(job)}" aria-label="${escapeHtml(name)}的進度"></progress>` : ''}
                    <div class="ys-cwci-report" data-ys-cwci-job-details="${Number(job.id)}" hidden></div>
                </article>
            `;
        }).join('') + (list.length > JOBS_SHOWN && !showAllJobs
            ? `<div class="ys-cwci-actions"><button type="button" class="ysca-btn" data-ys-cwci-jobs-more>看更早的 ${list.length - JOBS_SHOWN} 筆</button></div>`
            : '');

        openReports.forEach((html, id) => {
            const panel = jobs.querySelector(`[data-ys-cwci-job-details="${id}"]`);
            if (panel) {
                panel.innerHTML = html;
                panel.hidden = false;
            }
        });
    };

    const loadJobs = () => api(`${apiPath}/jobs`)
        .then((items) => {
            renderJobs(items);
            return items;
        })
        .catch((error) => {
            jobs.innerHTML = `<p class="ys-cwci-error" role="alert">工作紀錄沒有讀到：${escapeHtml(errorText(error))}</p>`;
            return [];
        });

    /* ── 0.8.0 SQL 備份：直接下載到電腦（主機不留檔）；還原時上傳 .sql 並輸入「還原」兩個字 ── */
    const showRestoreResult = (html, failed = false) => {
        if (restoreResult) {
            restoreResult.hidden = false;
            restoreResult.classList.toggle('is-error', failed);
            restoreResult.innerHTML = html;
        }
    };

    /*
     * 「還原前要先下載」的關卡，只有下載真的成功才解鎖。
     * 頁面自己取回備份：HTTP 200、檔頭是本外掛的備份、檔尾是完成標記加上目前的 v2 簽章行，才存檔並解鎖。
     * 被拒（前綴重疊、字元集不安全、權限）、中途出錯或連不上時維持鎖住並顯示白話原因。
     * 關卡以最近一次下載為準：每次開始下載先鎖住。整份備份會先放在瀏覽器裡再存檔。
     */
    const BACKUP_HEAD = '-- YS CART WC import SQL backup\n';
    const BACKUP_COMPLETE_TAIL = /\n-- YS CART WC import SQL backup complete\n-- ys-cwci-sig: v2 [a-f0-9]{64}\n$/;
    let backupDownloadBusy = false;

    const setBackupGate = (open) => {
        backupDownloadedThisPage = open;
        const submit = restoreForm ? restoreForm.querySelector('[data-ys-cwci-restore-submit]') : null;
        if (submit) {
            submit.disabled = !open;
        }
    };

    // 伺服器訊息經過 esc_html（WP 的錯誤 JSON）；解回一般文字，畫面插入時再跳脫一次。
    const plainServerText = (value) => String(value ?? '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&quot;/g, '"')
        .replace(/&#0?39;/g, "'")
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&amp;/g, '&')
        .replace(/\s+/g, ' ')
        .trim();

    const backupRefusalReason = async (response) => {
        let message = '';
        try {
            const body = JSON.parse(await response.text());
            message = plainServerText(body && body.message);
        } catch (error) {
            message = '';
        }
        return message || `伺服器沒有回傳備份（HTTP ${Number(response.status) || 0}），請重新整理頁面後再試一次。`;
    };

    const backupFilename = (response) => {
        const match = /filename="([^"]+)"/.exec(String(response.headers.get('Content-Disposition') || ''));
        return match && /^[A-Za-z0-9._-]+\.sql$/.test(match[1]) ? match[1] : 'ys-cwci-backup.sql';
    };

    // 產生到一半停下來的備份，伺服器在檔尾寫一行原因（哪張資料表、怎麼了）。
    const BACKUP_STOPPED_TAIL = /\n-- BACKUP INCOMPLETE\n-- ys-cwci-reason: ([^\n]+)\n$/;
    const backupStopReason = async (blob) => {
        const match = BACKUP_STOPPED_TAIL.exec(await blob.slice(Math.max(0, blob.size - 4096)).text());
        return match ? match[1].trim() : '';
    };

    const isCompleteBackupBlob = async (blob) => {
        const head = await blob.slice(0, BACKUP_HEAD.length).text();
        const tail = await blob.slice(Math.max(0, blob.size - 512)).text();
        return head === BACKUP_HEAD && BACKUP_COMPLETE_TAIL.test(tail);
    };

    const saveBackupBlob = (blob, filename) => {
        const url = window.URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = filename;
        anchor.hidden = true;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        setTimeout(() => window.URL.revokeObjectURL(url), 60000);
    };

    // 步驟裡的下載鈕把結果寫在那一步裡；「用備份還原」的下載鈕寫在還原表單下面。
    const backupStepOf = (link) => (link && typeof link.closest === 'function' ? link.closest('[data-ys-cwci-backup]') : null);
    const showBackupDownloadResult = (link, html, failed = false) => {
        const step = backupStepOf(link);
        const log = step ? step.querySelector('[data-ys-cwci-backup-log]') : null;
        if (log) {
            log.hidden = html === '' || !failed;
            log.innerHTML = html;
            const fallback = step.querySelector('[data-ys-cwci-backup-fallback]');
            if (fallback) { fallback.hidden = !failed; }
            return;
        }
        showRestoreResult(html, failed);
    };
    const showBackupWait = (link, waiting) => {
        const step = backupStepOf(link);
        const note = step ? step.querySelector('[data-ys-cwci-backup-wait]') : null;
        if (note) {
            note.hidden = !waiting;
        } else if (waiting) {
            showRestoreResult('<span>正在準備備份，資料多時要幾分鐘。下載完成前不要關掉這一頁。</span>');
        }
    };

    /* ── 錯誤紀錄：下載備份、還原出錯的最近幾筆（時間是網站時區）。剛剛出錯的那一筆，訊息後面有一顆鈕直接打開 ── */
    const logLink = (message) => (logBody && message.includes('「錯誤紀錄」')
        ? '<button type="button" class="ysca-btn ysca-btn--sm" data-ys-cwci-open="log">看錯誤紀錄</button>'
        : '');
    const loadErrorLog = () => {
        if (!logBody) {
            return Promise.resolve();
        }
        return api(`${apiPath}/backups/errors`)
            .then((data) => {
                const rows = Array.isArray(data?.rows) ? data.rows : [];
                logSum.textContent = rows.length ? `${rows.length} 筆` : '沒有紀錄';
                logBody.hidden = !rows.length;
                logBody.innerHTML = rows.length ? `<ul class="ys-cwci-items">${rows.map((row) => `
                    <li class="ys-cwci-item">
                        <div class="ys-cwci-item__name"><strong>${escapeHtml(row.kind)}</strong><span class="ys-cwci-muted">${escapeHtml(row.time || '沒有時間')}</span></div>
                        <div class="ys-cwci-item__meta">${row.reason ? `<div>${escapeHtml(row.reason)}</div>` : ''}<div${row.reason ? ' class="ys-cwci-muted"' : ''}>${escapeHtml(row.text)}</div></div>
                    </li>`).join('')}</ul>` : '';
            })
            .catch((error) => {
                logSum.textContent = '沒有讀到';
                logBody.hidden = false;
                logBody.innerHTML = `<p class="ys-cwci-error" role="alert">錯誤紀錄沒有讀到：${escapeHtml(errorText(error))}</p>`;
            });
    };

    /* 回傳這次有沒有下載成功。 */
    const downloadBackup = async (link) => {
        if (backupDownloadBusy) {
            return false;
        }
        backupDownloadBusy = true;
        setBackupGate(false);
        setBusy(link, true);
        showBackupWait(link, true);
        setStatus('正在產生並下載 SQL 備份，完成前請不要關閉頁面');
        try {
            let response;
            try {
                response = await fetch(backupDownloadUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce, Accept: 'application/json, application/sql' }
                });
            } catch (networkError) {
                throw new Error('連不上伺服器，備份沒有下載。請確認網路連線後再試一次。');
            }
            if (response.status !== 200) {
                throw new Error(await backupRefusalReason(response));
            }
            let blob;
            try {
                blob = await response.blob();
            } catch (readError) {
                throw new Error('備份下載到一半中斷了，檔案不完整。請再按一次「下載 SQL 備份」。');
            }
            if (!(await isCompleteBackupBlob(blob))) {
                throw new Error(await backupStopReason(blob) || '下載的備份不完整（可能是伺服器產生備份時中途出錯），請再按一次「下載 SQL 備份」。');
            }
            saveBackupBlob(blob, backupFilename(response));
            setBackupGate(true);
            setStatus('SQL 備份下載完成，請確認瀏覽器已存好檔案');
            showBackupDownloadResult(link, '<strong>SQL 備份下載完成</strong><span>請確認瀏覽器已存好檔案；現在可以還原。</span>');
            return true;
        } catch (error) {
            setBackupGate(false);
            const reason = (error && error.message) || '備份沒有下載成功。';
            setStatus(`備份沒有下載成功，還原仍然鎖住：${reason}`);
            showBackupDownloadResult(link, `<strong>備份沒有下載成功，還原仍然鎖住</strong><span>${escapeHtml(reason)}</span>${logLink(reason)}`, true);
            loadErrorLog();
            return false;
        } finally {
            backupDownloadBusy = false;
            showBackupWait(link, false);
            setBusy(link, false);
        }
    };

    const restoreUpload = async (form) => {
        const data = new FormData(form);
        const file = data.get('backup');
        const confirmText = String(data.get('confirm') || '').trim();
        const submit = form.querySelector('[data-ys-cwci-restore-submit]');

        if (!backupDownloadedThisPage) {
            showRestoreResult('<strong>請先按「下載 SQL 備份」並等它下載完成，留一份目前的資料，再還原。</strong>', true);
            return;
        }
        if (!file || !file.name) {
            showRestoreResult('<strong>請選擇要還原的 SQL 備份檔。</strong>', true);
            return;
        }
        if (confirmText !== '還原') {
            showRestoreResult('<strong>請在確認欄輸入「還原」兩個字。</strong>', true);
            return;
        }
        const agreed = await askDialog({
            title: `用 ${file.name} 還原？`,
            text: '現在的資料會全部換成這份備份的內容，備份之後新增的訂單、會員與設定都救不回來。',
            ok: '還原資料庫',
            danger: true
        });
        if (!agreed) {
            return;
        }

        data.set('confirm', 'RESTORE');
        setBusy(submit, true);
        showRestoreResult('<strong>還原中，請不要關掉這一頁。</strong>');
        try {
            const response = await fetch(`${restUrl}/backups/restore`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce },
                body: data
            });
            const result = await response.json();
            if (result.code) {
                throw new Error(errorText(result, '還原失敗。'));
            }
            const tables = Number(result.restored?.tables || 0);
            const rows = Number(result.restored?.rows || 0);
            const warnings = Array.isArray(result.restored?.warnings) ? result.restored.warnings : [];
            showRestoreResult(`<strong>還原完成</strong><span>已換回 ${tables} 張資料表、${rows} 筆資料。請重新整理頁面確認資料；若被登出，請重新登入。</span>${warnings.map((warning) => `<span>${escapeHtml(String(warning))}</span>`).join('')}${logLink(warnings.join(''))}`);
            form.reset();
            loadErrorLog();
        } catch (error) {
            const reason = error.message || '請確認檔案是本外掛下載的完整備份。';
            showRestoreResult(`<strong>還原失敗</strong><span>${escapeHtml(reason)}</span>${logLink(reason)}`, true);
            loadErrorLog();
        } finally {
            setBusy(submit, false);
        }
    };

    /* ── 確認視窗：寫清楚會怎樣，一打開停在「取消」；Esc、按旁邊都算取消，關掉後回到原本那顆鈕 ── */
    const dialog = root.querySelector('[data-ys-cwci-dialog]');
    let closeDialog = null;
    const askDialog = ({ title, text, ok, danger = false, mode = '' }) => new Promise((resolve) => {
        if (!dialog) {
            resolve(null);
            return;
        }
        const opener = document.activeElement;
        const okButton = dialog.querySelector('[data-ys-cwci-dialog-ok]');
        const cancelButton = dialog.querySelector('[data-ys-cwci-dialog-cancel]');
        const modeBox = dialog.querySelector('[data-ys-cwci-dialog-mode]');
        dialog.querySelector('[data-ys-cwci-dialog-title]').textContent = title;
        dialog.querySelector('[data-ys-cwci-dialog-text]').textContent = text;
        okButton.textContent = ok;
        okButton.className = `ysca-btn ${danger ? 'ysca-btn--danger' : 'ysca-btn--primary'}`;
        modeBox.hidden = !mode;
        modeBox.querySelectorAll('input').forEach((input) => { input.checked = input.value === mode; });
        closeDialog = (agreed) => {
            closeDialog = null;
            dialog.hidden = true;
            if (opener && typeof opener.focus === 'function') { opener.focus(); }
            const picked = modeBox.querySelector('input:checked');
            resolve(agreed ? { mode: picked ? picked.value : '' } : null);
        };
        dialog.hidden = false;
        cancelButton.focus();
    });
    if (dialog) {
        dialog.addEventListener('click', (event) => {
            if (!closeDialog) { return; }
            if (event.target === dialog || event.target.closest('[data-ys-cwci-dialog-cancel]')) { closeDialog(false); return; }
            if (event.target.closest('[data-ys-cwci-dialog-ok]')) { closeDialog(true); }
        });
        dialog.addEventListener('keydown', (event) => {
            if (!closeDialog) { return; }
            if (event.key === 'Escape') { event.preventDefault(); closeDialog(false); return; }
            if (event.key !== 'Tab') { return; }
            const stops = Array.from(dialog.querySelectorAll('button, input')).filter((node) => !node.disabled && node.offsetParent !== null);
            const at = stops.indexOf(document.activeElement);
            const next = event.shiftKey ? at - 1 : at + 1;
            event.preventDefault();
            stops[(next + stops.length) % stops.length].focus();
        });
    }

    /* ── 0.8.0 搬站檔案存放位置：只顯示白話狀態與數量，不顯示伺服器路徑 ── */
    const storagePlacementText = {
        override: ['使用你指定的位置', '放在 wp-config.php 的 YS_CWCI_PRIVATE_DIR 那個資料夾裡的 ys-cwci-private 子資料夾。'],
        outside: ['放在網站根目錄外', '網站網址讀不到這個位置。'],
        uploads: ['放在上傳資料夾內的私有資料夾', '資料夾名稱不可猜，而且已實測網站讀不到裡面的檔案。'],
        blocked: ['已停止寫入搬站檔案', '找不到確定安全的位置，匯出與上傳套件暫時不能用；SQL 備份的下載與還原不受影響。']
    };

    const storageReasonText = {
        network_subsite: '這是多站網路的子站，不使用網站根目錄外的位置。',
        subdirectory_install: 'WordPress 裝在子目錄，網站根目錄外的位置可能仍在網站範圍內。',
        outside_inside_webroot: '網站根目錄的上一層仍在網站讀得到的範圍內。',
        outside_parent_public: '網站根目錄的上一層本身也是對外網站（有首頁檔）。',
        outside_other_wordpress: '網站根目錄的上一層還有別的 WordPress（共用主機），不混放檔案。',
        outside_owner_mismatch: '上一層的 ys-cwci-private 資料夾屬於別的網站，或本站的安全金鑰換過。',
        outside_not_dedicated: '上一層已經有一個 ys-cwci-private 資料夾，裡面有別的檔，不是本外掛建的，不接手。',
        outside_symlink: '上一層的 ys-cwci-private 是捷徑（symlink），可能指到別的地方，不使用。',
        outside_owner_uid: '上一層的 ys-cwci-private 資料夾的擁有者不是網站程式的執行帳號，不使用。',
        outside_not_writable: '網站根目錄的上一層沒有寫入權限。',
        outside_unavailable: '無法判斷網站根目錄的位置。',
        unproven: '上傳資料夾內的位置還沒實測過，請按「重新檢查」。',
        unknown: '實測結果無法判斷（連對照檔也讀不到，可能是 CDN、防火牆或主機設定），不使用上傳資料夾。',
        open: '實測發現網站讀得到上傳資料夾內的檔案（主機沒有擋），不能放在這裡。',
        owner_mismatch: '上傳資料夾內的私有資料夾屬於別的網站，或本站的安全金鑰換過。',
        override_missing: 'YS_CWCI_PRIVATE_DIR 指定的資料夾不存在。請先自己建好這個資料夾，外掛不會替你建。',
        override_unsafe_location: 'YS_CWCI_PRIVATE_DIR 指到網站根目錄、wp-content、上傳資料夾，或它們的上層，不能使用。請改指到網站根目錄外的專用資料夾。',
        override_not_dedicated: 'YS_CWCI_PRIVATE_DIR 那個資料夾裡已經有 ys-cwci-private，裡面有別的檔，不是本外掛建的，不接手。',
        override_symlink: 'YS_CWCI_PRIVATE_DIR 那個資料夾裡的 ys-cwci-private 是捷徑（symlink），不使用。',
        override_owner_uid: 'YS_CWCI_PRIVATE_DIR 那個資料夾裡的 ys-cwci-private 擁有者不是網站程式的執行帳號，不使用。',
        override_not_writable: 'YS_CWCI_PRIVATE_DIR 指定的資料夾沒有寫入權限。',
        override_owner_mismatch: 'YS_CWCI_PRIVATE_DIR 那個資料夾裡的 ys-cwci-private 屬於別的網站，或本站的安全金鑰換過。',
        override_unproven: 'YS_CWCI_PRIVATE_DIR 指在網站讀得到的範圍內，還沒實測過，請按「重新檢查」。',
        override_public: 'YS_CWCI_PRIVATE_DIR 指的位置實測讀得到，不能使用。',
        override_unknown: 'YS_CWCI_PRIVATE_DIR 指的位置實測結果無法判斷，不能使用。'
    };

    const openFold = (name, move = true) => {
        const fold = root.querySelector(`[data-ys-cwci-fold="${name}"]`);
        if (!fold) {
            return;
        }
        fold.open = true;
        if (move) {
            fold.scrollIntoView({ block: 'start' });
            fold.querySelector('summary')?.focus({ preventScroll: true });
        }
    };

    let legacyCount = 0;
    const renderStorage = (data) => {
        if (!storageBody) {
            return;
        }
        const diagnosis = data?.diagnosis || {};
        const placement = String(diagnosis.placement || 'blocked');
        const blocked = placement === 'blocked' || !storagePlacementText[placement];
        const [title, desc] = storagePlacementText[blocked ? 'blocked' : placement];
        const ttl = Number(data?.ttl_hours || 24);
        const legacy = data?.legacy || {};
        const legacyFiles = Number(legacy.files || 0) + Number(legacy.sql_files || 0);
        const parts = [`<p class="ys-cwci-text"><strong>${escapeHtml(title)}</strong>：${escapeHtml(desc)}沒用到的套件 ${ttl} 小時後自動刪除。</p>`];

        if (blocked) {
            const reasons = [];
            const overrideCode = String(diagnosis.override || 'not_set');
            if (overrideCode !== 'not_set') {
                reasons.push(storageReasonText[overrideCode] || overrideCode);
            } else {
                reasons.push(storageReasonText[String(diagnosis.outside || '')] || String(diagnosis.outside || ''));
                reasons.push(storageReasonText[String(diagnosis.uploads || '')] || String(diagnosis.uploads || ''));
            }
            parts.push(`
                <div class="ys-admin-note">
                    <p><strong>原因</strong></p>
                    ${reasons.filter(Boolean).map((reason) => `<p>${escapeHtml(reason)}</p>`).join('')}
                    <p><strong>處理方式</strong></p>
                    <p>在 wp-config.php 加上 <code>define('YS_CWCI_PRIVATE_DIR', '網站根目錄外、已建好的資料夾');</code> 後按「重新檢查」（外掛會在那個資料夾裡建 ys-cwci-private 子資料夾，不動資料夾裡其他東西），或請主機商擋下上傳資料夾內的 .zip 讀取。</p>
                </div>`);
        }

        if (legacyFiles > 0) {
            parts.push(`
                <div class="ys-cwci-legacy">
                    <p class="ys-cwci-text"><strong>上傳資料夾內還有舊版（0.7.x）留下的 ${legacyFiles} 個搬站檔案（約 ${escapeHtml(formatBytes(legacy.bytes))}）。</strong>這些檔案可能被直接下載，建議立刻刪除。</p>
                    <button type="button" class="ysca-btn ysca-btn--danger" data-ys-cwci-storage-purge>全部刪除</button>
                </div>`);
        }
        if (Number(legacy.unmanaged || 0) > 0) {
            parts.push(`<p class="ys-cwci-text">舊資料夾裡另有 ${Number(legacy.unmanaged)} 個不是本外掛建立的檔案，不會自動刪除，請自行確認。</p>`);
        }

        storageBody.innerHTML = parts.join('');
        if (storageSum) {
            storageSum.textContent = legacyFiles > 0 ? `還有 ${legacyFiles} 個舊檔要刪` : title;
        }
        // 舊檔可能被直接下載：第一次讀到就打開，不等人自己去找。
        if (legacyFiles > 0 && legacyCount === 0) {
            openFold('storage', false);
        }
        legacyCount = legacyFiles;
        if (flow) {
            flow.setBlocked(blocked);
        }
    };

    const loadStorage = () => api(`${apiPath}/storage/status`)
        .then((data) => {
            renderStorage(data);
            return data;
        })
        .catch((error) => {
            if (storageBody) {
                storageBody.innerHTML = `<p class="ys-cwci-error" role="alert">檔案存放位置沒有讀到：${escapeHtml(errorText(error))}</p>`;
            }
            return null;
        });

    const recheckStorage = async (button) => {
        setBusy(button, true);
        try {
            const data = await api(`${apiPath}/storage/recheck`, { method: 'POST' });
            renderStorage(data);
            const blocked = String(data?.diagnosis?.placement || 'blocked') === 'blocked';
            setStatus(blocked ? '檢查過了，還是找不到安全的位置，請照「檔案存放位置」裡的處理方式做。' : '檢查過了，現在的位置可以用', blocked ? 'error' : 'ok');
        } catch (error) {
            setStatus(errorText(error, '沒有檢查完，請再按一次「重新檢查」。'), 'error');
        } finally {
            setBusy(button, false);
        }
    };

    const purgeLegacyStorage = async (button) => {
        const agreed = await askDialog({
            title: `刪除舊版留下的 ${legacyCount} 個檔案？`,
            text: '包含以前的搬站檔案和 SQL 備份，刪除後救不回來。',
            ok: '全部刪除',
            danger: true
        });
        if (!agreed) {
            return;
        }
        setBusy(button, true);
        try {
            renderStorage(await api(`${apiPath}/storage/legacy-purge`, { method: 'POST' }));
            setStatus('舊版檔案已刪除', 'ok');
        } catch (error) {
            setStatus(errorText(error, '沒有刪完，請再按一次「全部刪除」。'), 'error');
            setBusy(button, false);
        }
    };

    const getJob = (id) => api(`${apiPath}/jobs/${id}`);

    const runNext = async (id, button) => {
        setBusy(button, true);
        try {
            const result = await api(`${apiPath}/jobs/${id}/run-next`, { method: 'POST' });
            await loadJobs();
            // 失敗、別的視窗還在跑、之前就停了：寫發生了什麼與下一步，不說做完了。
            const stopped = ['failed', 'locked', 'cancelled', 'missing'].includes(String(result?.status || ''));
            setStatus(`#${id} ${stopped ? errorText(result, '這個工作之前就停了，這次沒有跑。請看「工作紀錄」裡這個工作的狀態。') : '這一批做完了'}`, stopped ? 'error' : 'ok');
        } catch (error) {
            setStatus(errorText(error, `#${id} 沒有做完，請再按一次。`), 'error');
        } finally {
            setBusy(button, false);
        }
    };

    const autoRun = async (id, button) => {
        if (autoRunningJobId) {
            setStatus(`#${autoRunningJobId} 還在執行，等它做完再按。`, 'error');
            return;
        }

        autoRunningJobId = id;
        setBusy(button, true);

        try {
            for (let step = 0; step < 1000; step++) {
                await api(`${apiPath}/jobs/${id}/run-next`, { method: 'POST' });
                const job = await getJob(id);
                await loadJobs();
                setStatus(`#${id} ${statusLabels[job.status] || '狀態讀不到'}，已處理 ${Number(job.processed_count || 0)} 筆`);
                if (isTerminal(job.status)) {
                    setStatus(job.status === 'completed' ? `#${id} 做完了` : `#${id} ${statusLabels[job.status] || '沒有做完'}，請看報告`, job.status === 'completed' ? 'ok' : 'error');
                    break;
                }
                await pause(180);
            }
        } catch (error) {
            setStatus(errorText(error, `#${id} 停下來了，請再按「自動執行」。`), 'error');
        } finally {
            autoRunningJobId = null;
            setBusy(button, false);
            await loadJobs();
        }
    };

    /* 報告列的種類（伺服器的 entity 是單數）。 */
    const reportEntityLabels = {
        customer: '客戶', product: '商品', variant: '規格', order: '訂單', subscription: '訂閱', coupon: '優惠券', payment_token: '信用卡',
        field_summary: '匯入摘要', job: '工作', mail: '通知信', digital_file: '下載檔', backup_restore: '資料庫還原', backup_download: '資料庫備份',
        download_permission: '下載權限'
    };

    /* 一列的說明：要點開才列編號的清單（伺服器給 folded）收成一行，其他照整句。 */
    const reportText = (row) => {
        const items = Array.isArray(row.folded?.items) ? row.folded.items : [];
        if (!items.length) {
            return `<span>${escapeHtml(row.text || row.message || '')}</span>`;
        }
        return `<details class="ys-cwci-report__fold"><summary>${escapeHtml(row.folded.lead || '')}</summary>`
            + `<ul>${items.map((item) => `<li>${escapeHtml(item)}</li>`).join('')}</ul></details>`;
    };

    /* 報告開在按的那一列裡（步驟的結果與工作紀錄各有一格）。 */
    const reportPanel = (id, button) => {
        const selector = `[data-ys-cwci-job-details="${id}"]`;
        const row = button && typeof button.closest === 'function' ? button.closest('[data-ys-cwci-row]') : null;
        return (row && row.querySelector(selector)) || root.querySelector(selector);
    };

    /* 匯入報告／錯誤：每列一句店家看得懂的話（伺服器組好的 text，不寫客戶個資），一頁 200 列可翻頁，整份可下載 CSV。 */
    const showErrors = async (id, button, page = 1) => {
        setBusy(button, true);
        const panel = reportPanel(id, button);
        try {
            const result = await api(`${apiPath}/jobs/${id}/errors?page=${Math.max(1, Number(page) || 1)}`);
            const rows = Array.isArray(result?.rows) ? result.rows : [];
            const current = Math.max(1, Number(result?.page || 1));
            const pages = Math.max(1, Number(result?.pages || 1));
            const total = Math.max(0, Number(result?.total ?? rows.length));
            if (panel) {
                panel.hidden = false;
                const lines = rows.length
                    ? `<ul class="ys-cwci-report__rows">${rows.map((row) => `<li><strong>${escapeHtml(reportEntityLabels[row.entity] || entityLabels[row.entity] || '其他')} ${escapeHtml(row.source_id || '')}</strong>${reportText(row)}</li>`).join('')}</ul>`
                    : '<p class="ys-cwci-text">沒有要提醒的事。</p>';
                const pagerButton = (attrs, label) => `<button type="button" class="ysca-btn ysca-btn--sm" ${attrs}>${label}</button>`;
                const pager = `<div class="ys-cwci-report__head"><span>共 ${total} 列${pages > 1 ? `，第 ${current}／${pages} 頁` : ''}</span>`
                    + (current > 1 ? pagerButton(`data-ys-cwci-errors-page="${Number(id)}" data-page="${current - 1}"`, '上一頁') : '')
                    + (current < pages ? pagerButton(`data-ys-cwci-errors-page="${Number(id)}" data-page="${current + 1}"`, '下一頁') : '')
                    + (total > 0 ? pagerButton(`data-ys-cwci-errors-csv="${Number(id)}"`, '下載 CSV') : '')
                    + '</div>';
                // 沒有列的時候只寫一句，不再寫「共 0 列」。
                panel.innerHTML = total > 0 ? pager + lines : lines;
            }
        } catch (error) {
            setStatus(`報告沒有讀到：${error.message || '請再按一次。'}`, 'error');
        } finally {
            setBusy(button, false);
        }
    };

    /* 整份報告存成 CSV（伺服器組好，不寫客戶姓名、電話、地址、Email）。 */
    const downloadReportCsv = async (id, button) => {
        setBusy(button, true);
        try {
            const result = await api(`${apiPath}/jobs/${id}/errors-csv`);
            const csv = typeof result?.csv === 'string' ? result.csv : '';
            if (csv === '') {
                throw new Error(`#${id} 的匯入報告是空的`);
            }
            saveBackupBlob(new Blob([csv], { type: 'text/csv;charset=utf-8' }), String(result.filename || `ys-cart-wc-import-job-${id}-report.csv`));
            setStatus(`#${id} 匯入報告已存成 CSV（${Number(result.rows || 0)} 列）`, 'ok');
        } catch (error) {
            setStatus(error.message || `#${id} 下載匯入報告失敗`, 'error');
        } finally {
            setBusy(button, false);
        }
    };

    root.addEventListener('click', (event) => {
        const runButton = event.target.closest('[data-ys-cwci-run]');
        const autoRunButton = event.target.closest('[data-ys-cwci-auto-run]');
        const refreshButton = event.target.closest('[data-ys-cwci-refresh]');
        const moreJobsButton = event.target.closest('[data-ys-cwci-jobs-more]');
        const errorButton = event.target.closest('[data-ys-cwci-errors]');
        const errorPageButton = event.target.closest('[data-ys-cwci-errors-page]');
        const errorCsvButton = event.target.closest('[data-ys-cwci-errors-csv]');
        const backupDownloadLink = event.target.closest('[data-ys-cwci-backup-download]');
        const storageRecheckButton = event.target.closest('[data-ys-cwci-storage-recheck]');
        const storagePurgeButton = event.target.closest('[data-ys-cwci-storage-purge]');
        const helpButton = event.target.closest('[data-ys-cwci-help]');
        const openButton = event.target.closest('[data-ys-cwci-open]');
        const toastClose = event.target.closest('[data-ys-cwci-toast-close]');

        if (runButton) {
            runNext(Number(runButton.getAttribute('data-ys-cwci-run')), runButton);
        }

        if (autoRunButton) {
            autoRun(Number(autoRunButton.getAttribute('data-ys-cwci-auto-run')), autoRunButton);
        }

        if (refreshButton) {
            setBusy(refreshButton, true);
            Promise.all([loadCapabilities(), loadJobs(), loadStorage(), loadErrorLog()])
                .then(() => setStatus('已重新整理', 'ok'))
                .catch((error) => setStatus(`沒有讀到最新狀態：${errorText(error)}`, 'error'))
                .finally(() => setBusy(refreshButton, false));
        }

        if (moreJobsButton) {
            showAllJobs = true;
            renderedJobs = '';
            loadJobs();
        }

        if (errorButton) {
            // 已經打開的再按一次就收起來。
            const id = Number(errorButton.getAttribute('data-ys-cwci-errors'));
            const panel = reportPanel(id, errorButton);
            if (panel && !panel.hidden) {
                panel.hidden = true;
                panel.innerHTML = '';
            } else {
                showErrors(id, errorButton);
            }
        }

        if (errorPageButton) {
            showErrors(Number(errorPageButton.getAttribute('data-ys-cwci-errors-page')), errorPageButton, Number(errorPageButton.getAttribute('data-page')));
        }

        if (errorCsvButton) {
            downloadReportCsv(Number(errorCsvButton.getAttribute('data-ys-cwci-errors-csv')), errorCsvButton);
        }

        if (backupDownloadLink) {
            // 攔下連結導覽，改由頁面取回備份；HTTP 200 而且內容完整才存檔並解開還原關卡。
            event.preventDefault();
            downloadBackup(backupDownloadLink).then((saved) => {
                // 步驟裡的下載成功：直接到下一步，不用再按一次。
                if (saved && flow && backupStepOf(backupDownloadLink)) {
                    flow.backedUp('saved');
                }
            });
        }

        if (storageRecheckButton) {
            recheckStorage(storageRecheckButton);
        }

        if (storagePurgeButton) {
            purgeLegacyStorage(storagePurgeButton);
        }

        if (helpButton) {
            const text = document.getElementById(helpButton.getAttribute('aria-controls'));
            if (text) {
                text.hidden = !text.hidden;
                helpButton.setAttribute('aria-expanded', text.hidden ? 'false' : 'true');
            }
        }

        if (openButton) {
            openFold(openButton.getAttribute('data-ys-cwci-open'));
        }

        if (toastClose) {
            toastClose.closest('.ysca-toast').remove();
        }
    });

    // 「直接下載（大型資料庫）」用同一個下載網址（權限、nonce、字元集檢查相同），
    // 但沒有任何點擊處理：瀏覽器照連結串流存檔，不經過頁面，所以不會解鎖還原。
    root.querySelectorAll('[data-ys-cwci-backup-download], [data-ys-cwci-backup-direct]').forEach((link) => {
        link.setAttribute('href', backupDownloadUrl);
    });

    if (restoreForm) {
        restoreForm.addEventListener('submit', (event) => {
            event.preventDefault();
            restoreUpload(restoreForm);
        });
    }

    /* 一行一組「鍵=值」；格式不對的行略過，伺服器端會再過濾一次。 */
    const parsePairs = (text) => {
        const map = {};
        String(text || '').split(/\r?\n/).forEach((line) => {
            const parts = line.split('=').map((part) => String(part || '').trim());
            if (parts.length === 2 && parts[0] && parts[1]) { map[parts[0]] = parts[1]; }
        });
        return map;
    };

    /* 各資料類型自己的匯入設定（訂閱的運送方式與重建、訂單的歷史未付款、客戶與訂單的生日禮與保留新站改過的地址、商品的冷藏冷凍對應）。
       只帶這一類用得到的；沒填、沒勾的不送。 */
    const importOptions = (data, entity) => {
        const extras = {};
        if (entity === 'subscriptions') {
            const shippingMap = parsePairs(data.get('shipping_method_map'));
            if (Object.keys(shippingMap).length) { extras.shipping_method_map = shippingMap; }
            /* 照這份套件重建：YS CART 訂閱編號，用逗號、空白或換行分開；不是正整數的略過，伺服器端會再過濾一次。 */
            const rebuild = String(data.get('rebuild_subscriptions') || '').split(/[\s,，、]+/).filter((part) => /^[1-9][0-9]{0,9}$/.test(part)).map(Number);
            if (rebuild.length) {
                extras.rebuild_subscriptions = [...new Set(rebuild)];
                if (data.get('fulfillment_done')) { extras.fulfillment_done = true; }
            }
        }
        if (entity === 'orders' && data.get('cancel_unpaid_history')) { extras.cancel_unpaid_history = true; }
        if (['customers', 'orders'].includes(entity) && data.get('issue_birthday_gift')) { extras.issue_birthday_gift = true; }
        if (['customers', 'orders'].includes(entity) && data.get('keep_new_site_address')) { extras.keep_new_site_address = true; }
        if (entity === 'products') {
            const map = parsePairs(data.get('temperature_layer_map'));
            if (Object.keys(map).length) { extras.temperature_layer_map = map; }
        }
        return extras;
    };

    /* 選到哪幾種資料，就只顯示那幾種用得到的欄位（屬性可以用空格列多種）。回傳有沒有任何一欄顯示。 */
    const toggleEntityOptions = (scope, entities) => {
        let shown = 0;
        scope.querySelectorAll('[data-ys-cwci-entity-only]').forEach((node) => {
            const on = String(node.getAttribute('data-ys-cwci-entity-only') || '').split(' ').some((entity) => entities.includes(entity));
            node.hidden = !on;
            if (on) { shown++; }
        });
        return shown > 0;
    };

    /* ─────────────────────────────────────────────
       步驟：選資料 → 檢查 → 備份 → 開始匯入 → 結果（只打包時：選資料 → 打包 → 下載）
       每一步只有一顆主按鈕；做完的步驟收起來、留一行結果。
       進度存在瀏覽器（中斷後可以接著做），每一類一個工作，照 客戶 → 商品 → 訂單 → 優惠券 → 訂閱 的順序。
       ───────────────────────────────────────────── */

    const STATE_KEY = 'ys_cwci_wizard_state';
    const STATE_VERSION = 2;
    const STATE_HOURS = 24; // 套件留 24 小時，超過就接不下去
    const ENTITY_ORDER = ['customers', 'products', 'orders', 'coupons', 'subscriptions'];
    const FLOW_STEPS = {
        direct: ['choose', 'check', 'backup', 'run', 'done'],
        import: ['choose', 'check', 'backup', 'run', 'done'],
        export: ['choose', 'check', 'done']
    };
    const MODE_TEXT = { skip: '忽略已匯入', overwrite: '覆蓋已匯入' };

    const flowRoot = root.querySelector('[data-ys-cwci-flow]');
    const resumeCard = root.querySelector('[data-ys-cwci-resume]');
    const noneCard = root.querySelector('[data-ys-cwci-none]');

    const flow = flowRoot ? {
        caps: null,
        purpose: '',
        step: 'choose',
        items: [],            // 每一類（或每一個檔案）一筆
        mode: 'skip',         // 忽略已匯入 skip／覆蓋已匯入 overwrite
        statusData: null,     // 套件裡的訂單狀態
        ordersStatus: null,   // 選好的訂單狀態 { include:[], map:{} }
        sourceOptions: {},    // 每一類的打包設定（進階設定那幾欄）
        importExtras: {},     // 每一類的匯入設定（第 2 步按下一步時記下）
        otherSources: [],     // 店家答應「另外匯入」的來源（站上已經有別的來源的資料）
        backup: '',           // saved 下載了／skipped 跳過
        running: false,
        blocked: false,
        pendingResume: null,
        form: flowRoot.querySelector('[data-ys-cwci-choose]'),
        checkForm: flowRoot.querySelector('[data-ys-cwci-check]'),
        checkList: flowRoot.querySelector('[data-ys-cwci-check-list]'),
        runList: flowRoot.querySelector('[data-ys-cwci-run-list]'),
        doneList: flowRoot.querySelector('[data-ys-cwci-done-list]'),

        /* ── 進度存在瀏覽器（中斷後接著做） ── */
        saveState() {
            try {
                window.localStorage.setItem(STATE_KEY, JSON.stringify({
                    v: STATE_VERSION, purpose: this.purpose, step: this.step, mode: this.mode, backup: this.backup,
                    ordersStatus: this.ordersStatus, sourceOptions: this.sourceOptions, importExtras: this.importExtras, otherSources: this.otherSources,
                    items: this.items.map(({ file, ...rest }) => rest), ts: Date.now()
                }));
            } catch (e) { /* 無 storage 不阻擋 */ }
        },
        clearState() {
            try { window.localStorage.removeItem(STATE_KEY); } catch (e) { /* noop */ }
        },
        loadState() {
            try {
                const obj = safeParse(window.localStorage.getItem(STATE_KEY));
                return (obj && obj.v === STATE_VERSION && FLOW_STEPS[obj.purpose] && Array.isArray(obj.items) && obj.items.length) ? obj : null;
            } catch (e) { return null; }
        },

        /* ── 畫面 ── */
        setCaps(caps) {
            this.caps = caps;
            const can = { direct: !!caps.can_direct_transfer, import: !!caps.can_import, export: !!caps.can_export };
            const usable = Object.keys(can).filter((name) => can[name]);
            noneCard.hidden = usable.length > 0;
            flowRoot.hidden = usable.length === 0 || !!this.pendingResume;
            if (!usable.length) { return; }
            this.form.querySelectorAll('[data-ys-cwci-purpose]').forEach((label) => {
                label.hidden = !can[label.getAttribute('data-ys-cwci-purpose')];
            });
            this.form.querySelector('[data-ys-cwci-purpose-row]').hidden = usable.length < 2;
            if (!can[this.purpose]) { this.setPurpose(usable[0]); }
        },

        setPurpose(purpose) {
            this.purpose = purpose;
            this.form.querySelectorAll('input[name="purpose"]').forEach((input) => { input.checked = input.value === purpose; });
            flowRoot.querySelectorAll('[data-ys-cwci-for]').forEach((node) => {
                node.hidden = !node.getAttribute('data-ys-cwci-for').split(' ').includes(purpose);
            });
            this.syncChoose();
        },

        chosen() {
            return Array.from(this.form.querySelectorAll('input[name="entities"]'))
                .filter((input) => input.checked)
                .map((input) => input.value);
        },

        /* 第 1 步裡「選了才出現」的東西 */
        syncChoose() {
            const entities = this.purpose === 'import' ? [] : this.chosen();
            const overwrite = this.form.querySelector('input[name="mode"]:checked')?.value === 'overwrite';
            const source = this.form.querySelector('[data-ys-cwci-source-options]');
            const any = toggleEntityOptions(source, entities);
            source.hidden = this.purpose === 'import' || !any;
            this.form.querySelector('[data-ys-cwci-stock-note]').hidden = !overwrite || (this.purpose === 'direct' && !entities.includes('products'));
            this.form.querySelector('[data-ys-cwci-sub-before]').hidden = !entities.includes('subscriptions');
        },

        setBlocked(blocked) {
            this.blocked = blocked;
            this.form.querySelector('[data-ys-cwci-blocked]').hidden = !blocked;
            if (!this.running) { this.form.querySelector('[data-ys-cwci-main]').disabled = blocked; }
        },

        fieldError(name, message) {
            const node = flowRoot.querySelector(`[data-ys-cwci-error="${name}"]`);
            if (node) {
                node.textContent = message;
                node.hidden = !message;
                if (message) { node.scrollIntoView({ block: 'nearest' }); }
            }
        },

        stepNode(name) { return flowRoot.querySelector(`[data-ys-cwci-step="${name}"]`); },

        /* 換到某一步：前面的收起來留一行結果，後面的只剩標題 */
        go(name, move = true) {
            this.step = name;
            const steps = FLOW_STEPS[this.purpose];
            const at = steps.indexOf(name);
            steps.forEach((step, index) => {
                const node = this.stepNode(step);
                node.classList.toggle('is-current', index === at);
                node.classList.toggle('is-done', index < at);
                node.classList.toggle('is-skipped', step === 'backup' && index < at && this.backup !== 'saved');
                if (index === at) { node.setAttribute('aria-current', 'step'); } else { node.removeAttribute('aria-current'); }
                node.querySelector('.ys-cwci-step__body').hidden = index !== at;
                node.querySelector('[data-ys-cwci-sum]').textContent = index < at ? this.summary(step) : '';
            });
            this.syncEdit();
            if (name === 'backup') { this.stepNode('backup').querySelector('[data-ys-cwci-backup-log]').hidden = true; }
            if (name === 'run') { this.renderRun(); }
            if (name === 'done') { this.renderDone(); }
            if (move) {
                const title = this.stepNode(name).querySelector('.ys-cwci-step__title');
                title.focus({ preventScroll: true });
                this.stepNode(name).scrollIntoView({ block: 'nearest' });
            }
        },

        syncEdit() {
            const edit = this.stepNode('choose').querySelector('[data-ys-cwci-act="edit"]');
            edit.hidden = this.running || this.step === 'choose' || this.step === 'done';
        },

        /* 收起來的步驟留下的那一行 */
        summary(step) {
            if (step === 'choose') {
                // 上傳的檔案還沒讀完，先寫幾個檔案；讀完再換成是哪幾種資料。
                const names = this.items.some((item) => !item.entity)
                    ? `${this.items.length} 個檔案`
                    : [...new Set(this.items.map((item) => this.nameOf(item)))].join('、');
                return this.purpose === 'export' ? names : `${names}；${MODE_TEXT[this.mode]}`;
            }
            if (step === 'check') {
                return this.live().map((item) => `${this.nameOf(item)} ${formatCount(item.total)} 筆`).join('、');
            }
            if (step === 'backup') { return this.backup === 'saved' ? '已下載到電腦' : '沒有備份'; }
            if (step === 'run') {
                const skipped = this.live().filter((item) => item.state === 'skipped').length;
                return `匯完 ${this.live().length - skipped} 種${skipped ? `，略過 ${skipped} 種` : ''}`;
            }
            return '';
        },

        nameOf(item) { return entityLabels[item.entity] || item.name || '檔案'; },
        /* 這次真的要匯的：拿掉不匯的、沒有資料的 */
        live() { return this.items.filter((item) => !['dropped', 'empty'].includes(item.state)); },

        /* 一列：名稱、結果、按鈕；下面是紅字、灰字、進度條、報告 */
        rowHtml(item, index, { meta = '', note = '', badge = '', buttons = '', jobId = 0, bar = '' }) {
            return `
                <li class="ys-cwci-item" data-ys-cwci-row data-ys-cwci-item="${index}">
                    <div class="ys-cwci-item__name"><strong>${escapeHtml(this.nameOf(item))}</strong>${badge}</div>
                    <div class="ys-cwci-item__meta">${meta}</div>
                    <div class="ys-cwci-item__actions">${buttons}</div>
                    ${item.message ? `<p class="ys-cwci-error" role="alert">${escapeHtml(item.message)}</p>` : ''}
                    ${note ? `<p class="ys-cwci-text">${escapeHtml(note)}</p>` : ''}
                    ${[item.note, item.closing].filter(Boolean).map((text) => `<p class="ys-cwci-text">${escapeHtml(text)}</p>`).join('')}
                    ${bar}
                    ${jobId ? `<div class="ys-cwci-report" data-ys-cwci-job-details="${Number(jobId)}" hidden></div>` : ''}
                </li>`;
        },
        button(act, label, primary = false) {
            return `<button type="button" class="ysca-btn${primary ? ' ysca-btn--primary' : ''}" data-ys-cwci-act="${act}">${label}</button>`;
        },
        reportButton(jobId, label) {
            return `<button type="button" class="ysca-btn" data-ys-cwci-errors="${Number(jobId)}">${label}</button>`;
        },
        barHtml(item, value) {
            const label = escapeHtml(`${this.nameOf(item)}的進度`);
            return value === null
                ? `<progress class="ys-cwci-bar" aria-label="${label}"></progress>`
                : `<progress class="ys-cwci-bar" max="100" value="${value}" aria-label="${label}"></progress>`;
        },

        /* ── 1. 選資料 ── */
        async start() {
            this.fieldError('entities', '');
            this.fieldError('files', '');
            this.mode = this.form.querySelector('input[name="mode"]:checked')?.value === 'overwrite' ? 'overwrite' : 'skip';
            if (this.purpose === 'import') {
                const input = this.form.querySelector('[data-ys-cwci-files]');
                const files = Array.from(input.files || []);
                if (!files.length) { this.fieldError('files', '先選打包好的 .zip 檔。'); input.focus(); return; }
                this.items = files.map((file) => ({ entity: '', name: file.name, file, state: 'waiting' }));
            } else {
                const entities = this.chosen();
                if (!entities.length) {
                    this.fieldError('entities', this.purpose === 'export' ? '至少勾一種要打包的資料。' : '至少勾一種要匯入的資料。');
                    this.form.querySelector('input[name="entities"]').focus();
                    return;
                }
                this.items = ENTITY_ORDER.filter((entity) => entities.includes(entity)).map((entity) => ({ entity, state: 'waiting' }));
            }
            this.sourceOptions = Object.fromEntries(this.items.filter((item) => item.entity).map((item) => [item.entity, exportOptions(item.entity)]));
            this.importExtras = {};
            this.otherSources = [];
            this.ordersStatus = null;
            this.backup = '';
            this.go('check');
            await this.check();
        },

        /* ── 2. 檢查（匯出讀一遍，或上傳讀檔案清單） ── */
        async check() {
            this.running = true;
            this.syncEdit();
            this.fieldError('check', '');
            this.checkForm.querySelector('[data-ys-cwci-check-actions]').hidden = true;
            this.checkForm.querySelector('[data-ys-cwci-status-pick]').hidden = true;
            this.checkForm.querySelector('[data-ys-cwci-import-options]').hidden = true;
            toggleEntityOptions(this.checkForm, []);
            const note = this.checkForm.querySelector('[data-ys-cwci-check-note]');
            note.hidden = false;
            note.textContent = this.purpose === 'import' ? '正在上傳並讀檔案，請不要關掉這一頁。' : '正在讀資料，請不要關掉這一頁。';
            for (const item of this.items) {
                if (item.state !== 'waiting') { continue; }
                item.state = 'reading';
                item.message = '';
                this.renderCheck();
                try {
                    await this.prepare(item);
                } catch (error) {
                    item.state = 'failed';
                    item.message = errorText(error, '這一類沒有讀完，請再試一次。');
                }
                this.saveState();
                this.renderCheck();
            }
            this.items.sort((a, b) => ENTITY_ORDER.indexOf(a.entity) - ENTITY_ORDER.indexOf(b.entity));
            note.hidden = true;
            await this.loadStatuses();
            this.running = false;
            this.syncEdit();
            await loadJobs();
            this.afterCheck();
        },

        afterCheck() {
            const live = this.live();
            const entities = live.map((item) => item.entity);
            const stuck = this.items.some((item) => item.state === 'failed');
            this.stepNode('choose').querySelector('[data-ys-cwci-sum]').textContent = this.summary('choose');
            this.renderCheck();
            if (this.purpose === 'export') {
                if (!stuck && live.length) { this.finish(); return; }
                if (!live.length) { this.fieldError('check', '選的資料都沒有內容，沒有東西可以打包。按「修改」換別種資料。'); }
                return;
            }
            const optionBox = this.checkForm.querySelector('[data-ys-cwci-import-options]');
            optionBox.hidden = !toggleEntityOptions(this.checkForm, entities);
            this.checkForm.querySelector('[data-ys-cwci-check-actions]').hidden = !live.length;
            if (!live.length && !stuck) { this.fieldError('check', '這次沒有可以匯入的資料。按「修改」換別種資料或別的檔案。'); }
            // 只匯訂閱：前面的客戶、商品、訂單應該都好了，直接先逐筆看能不能匯。
            const only = live.length === 1 && live[0].entity === 'subscriptions' ? live[0] : null;
            if (only && only.state === 'ready' && !only.dry) { this.dryRun(this.items.indexOf(only)); }
        },

        /* 準備一類：同站或只打包＝建匯出工作跑完；檔案＝上傳後讀清單。做完有筆數與套件代號。 */
        async prepare(item) {
            if (this.purpose === 'import') {
                await this.upload(item);
                return;
            }
            if (!item.exportJobId) {
                const job = await api(`${apiPath}/export-jobs`, { method: 'POST', data: { entity: item.entity, options: { ...(this.sourceOptions[item.entity] || {}), wizard: this.purpose } } });
                item.exportJobId = Number(job?.id || 0);
                this.saveState();
            }
            const done = await this.runJobToEnd(item.exportJobId, item);
            if (String(done.status) !== 'completed') {
                item.exportJobId = 0;
                throw new Error(done.stop_message || `讀到一半停了（${statusLabels[done.status] || '狀態讀不到'}），請再試一次。`);
            }
            item.total = Number(done.success_count || 0);
            item.problems = Number(done.error_count || 0);
            item.packageRef = String(done.package_ref || '');
            item.fingerprint = String(window.ysCwciAdmin.siteFingerprint || '');
            item.state = item.total > 0 ? 'ready' : 'empty';
        },

        async upload(item) {
            if (!item.file) { throw new Error('這個檔案要重新選一次：按「修改」，再選一次檔案。'); }
            const data = new FormData();
            data.append('package', item.file);
            let info;
            try {
                const response = await fetch(`${restUrl}/packages/upload`, {
                    method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce }, body: data
                });
                info = await response.json();
            } catch (error) {
                throw new Error('檔案沒有傳上來。可能是網路斷了，或檔案超過主機的上傳大小限制。');
            }
            if (info.code) { throw info; }
            const counts = info.manifest?.entities || {};
            const found = ENTITY_ORDER.filter((entity) => Number(counts[entity] || 0) > 0);
            item.packageRef = String(info.package_ref || '');
            item.fingerprint = String(info.manifest?.source?.site_url_hash || '');
            item.source = String(info.manifest?.source?.site_url || '');
            item.packedAt = formatTime(info.manifest?.created_at);
            item.total = found.length ? Number(counts[found[0]]) : 0;
            item.entity = item.entity || found[0] || '';
            item.state = found.length ? 'ready' : 'empty';
        },

        checkMeta(item) {
            if (item.state === 'waiting') { return '等前面的讀完'; }
            if (item.state === 'reading') { return item.processed ? `已讀 ${formatCount(item.processed)} 筆` : '讀取中'; }
            if (item.state === 'empty') { return '沒有資料，這次不用匯'; }
            if (item.state === 'dropped') { return '這次不匯'; }
            if (item.state === 'failed') { return '沒有讀完'; }
            const parts = [`<strong>${formatCount(item.total)}</strong> 筆`];
            if (item.problems) { parts.push(`<span class="ys-cwci-bad">${formatCount(item.problems)} 筆讀的時候有問題</span>`); }
            if (item.source) { parts.push(escapeHtml(`來自 ${item.source.replace(/^https?:\/\//, '')}`)); }
            if (item.packedAt) { parts.push(escapeHtml(`${item.packedAt} 打包`)); }
            if (item.dry) {
                parts.push(item.dry.errors
                    ? `<span class="ys-cwci-bad">${formatCount(item.dry.errors)} 筆不能匯入</span>`
                    : '檢查過，都可以匯入');
            }
            return parts.join('、');
        },

        renderCheck() {
            this.checkList.innerHTML = this.items.map((item, index) => {
                const buttons = [];
                if (item.state === 'failed' && !this.running) {
                    buttons.push(this.button('check-retry', '再試一次', true), this.button('drop', '這次不匯'));
                }
                if (item.state === 'ready' && item.problems) { buttons.push(this.reportButton(item.exportJobId, '看有問題的')); }
                if (item.state === 'ready' && item.entity === 'subscriptions' && this.purpose !== 'export') {
                    if (item.dry) { buttons.push(this.reportButton(item.dry.jobId, '匯入報告')); }
                    if (!this.running) { buttons.push(this.button('dry-run', item.dry ? '再檢查一次' : '只檢查，不寫入')); }
                }
                return this.rowHtml(item, index, {
                    meta: this.checkMeta(item),
                    note: item.dry && item.otherSource ? '這個網站匯入過另一個來源的資料，正式匯入時會先問你。' : '',
                    buttons: buttons.join(''),
                    jobId: item.dry ? item.dry.jobId : (item.problems ? item.exportJobId : 0),
                    bar: item.state === 'reading' ? this.barHtml(item, item.percent ?? null) : ''
                });
            }).join('');
        },

        /* 訂閱：逐筆看能不能匯，不寫入。套件留著，之後可以直接接著匯入。 */
        async dryRun(index) {
            const item = this.items[index];
            if (!item || this.running) { return; }
            this.running = true;
            this.syncEdit();
            item.message = '';
            item.state = 'reading';
            item.processed = 0;
            this.renderCheck();
            this.checkForm.querySelector('[data-ys-cwci-main]').disabled = true;
            item.otherSource = false;
            try {
                const job = await this.createImportJob(item, importOptions(new FormData(this.checkForm), item.entity), { dry_run: true });
                const done = await this.runJobToEnd(Number(job.id), item);
                item.dry = { jobId: Number(job.id), success: Number(done.success_count || 0), errors: Number(done.error_count || 0) };
                if (String(done.status) !== 'completed') { throw new Error(done.stop_message || '沒有檢查完，請再按一次。'); }
            } catch (error) {
                item.message = errorText(error, '沒有檢查完，請再按一次。');
            }
            item.state = 'ready';
            this.running = false;
            this.syncEdit();
            this.checkForm.querySelector('[data-ys-cwci-main]').disabled = false;
            this.saveState();
            this.renderCheck();
            loadJobs();
        },

        /* ── 訂單狀態：預設全選；新站沒有的狀態要選一個 ── */
        async loadStatuses() {
            this.statusData = null;
            const orders = this.items.filter((item) => item.entity === 'orders' && item.state === 'ready');
            const box = this.checkForm.querySelector('[data-ys-cwci-status-pick]');
            if (this.purpose === 'export' || !orders.length) { box.hidden = true; return; }
            const rows = new Map();
            let targets = [];
            try {
                for (const item of orders) {
                    const data = await api(`${apiPath}/packages/order-statuses`, { method: 'POST', data: { package_ref: item.packageRef } });
                    targets = Array.isArray(data?.ys_statuses) ? data.ys_statuses : targets;
                    (Array.isArray(data?.statuses) ? data.statuses : []).forEach((row) => {
                        const old = rows.get(row.status);
                        rows.set(row.status, { ...row, count: Number(row.count || 0) + (old ? old.count : 0) });
                    });
                }
            } catch (error) {
                orders[0].note = '訂單狀態沒有讀到，會匯入全部狀態的訂單。';
                box.hidden = true;
                return;
            }
            this.statusData = { statuses: [...rows.values()], targets };
            box.hidden = !rows.size;
            this.checkForm.querySelector('[data-ys-cwci-status-list]').innerHTML = this.statusListHtml(this.statusData, this.ordersStatus);
        },

        statusListHtml(data, picked) {
            const sourceNames = window.ysCwciAdmin.sourceStatuses || {};
            const shopNames = window.ysCwciAdmin.shopStatuses || {};
            const shop = (status) => shopNames[status] || status;
            return data.statuses.map((row) => {
                const status = String(row.status || '');
                const name = status === '(unknown)' ? '沒有狀態' : (sourceNames[status] || status);
                const mapped = row.mapped_to ? String(row.mapped_to) : '';
                const checked = !picked || !picked.include?.length || picked.include.includes(status);
                const chosen = picked?.map?.[status] || '';
                const target = mapped
                    ? `<span class="ys-cwci-muted">匯成「${escapeHtml(shop(mapped))}」</span>`
                    : `<label class="ys-cwci-status__map"><span>新站沒有這個狀態，匯成</span>
                        <select class="ysca-select ys-cwci-w-md" data-ys-cwci-status-map="${escapeHtml(status)}">${data.targets.map((value) => `<option value="${escapeHtml(value)}"${value === chosen ? ' selected' : ''}>${escapeHtml(shop(value))}</option>`).join('')}</select></label>`;
                return `
                    <li class="ys-cwci-status">
                        <label class="ys-admin-check"><input type="checkbox" data-ys-cwci-status value="${escapeHtml(status)}"${checked ? ' checked' : ''}> ${escapeHtml(name)}</label>
                        <span class="ys-cwci-status__count">${formatCount(row.count)} 筆</span>
                        ${target}
                    </li>`;
            }).join('');
        },

        collectStatuses() {
            const list = this.checkForm.querySelector('[data-ys-cwci-status-list]');
            const boxes = Array.from(list.querySelectorAll('[data-ys-cwci-status]'));
            const checked = boxes.filter((box) => box.checked).map((box) => String(box.value));
            const include = (checked.length === boxes.length) ? [] : checked; // 全選＝不過濾
            const map = {};
            list.querySelectorAll('[data-ys-cwci-status-map]').forEach((select) => {
                map[String(select.getAttribute('data-ys-cwci-status-map'))] = String(select.value);
            });
            return { include, map, none: boxes.length > 0 && !checked.length };
        },

        /* 第 2 步按「下一步」 */
        confirmCheck() {
            this.fieldError('check', '');
            this.fieldError('statuses', '');
            const failed = this.items.find((item) => item.state === 'failed');
            if (failed) {
                this.fieldError('check', `「${this.nameOf(failed)}」沒有讀完：按「再試一次」，或按「這次不匯」。`);
                return;
            }
            if (this.statusData && this.statusData.statuses.length) {
                const picked = this.collectStatuses();
                if (picked.none) {
                    this.fieldError('statuses', '至少勾一個狀態。這次不匯訂單的話，按上面的「修改」取消訂單。');
                    return;
                }
                this.ordersStatus = { include: picked.include, map: picked.map };
            }
            const data = new FormData(this.checkForm);
            this.importExtras = Object.fromEntries(this.live().map((item) => [item.entity, importOptions(data, item.entity)]));
            this.go('backup');
            this.saveState();
        },

        /* ── 3. 備份 ── */
        backedUp(how) {
            if (this.step !== 'backup') { return; }
            this.backup = how;
            this.go('run');
            this.saveState();
        },

        /* ── 4. 匯入 ── */
        importJobOptions(item, extras = this.importExtras[item.entity] || {}) {
            const options = {
                ...extras,
                package_ref: item.packageRef, // 0.8.0：不透明代號，伺服器端再對照實際位置
                source_fingerprint: item.fingerprint,
                wizard: this.purpose,
                mode: this.mode === 'overwrite' ? 'overwrite' : 'skip'
            };
            if (item.entity === 'orders' && this.ordersStatus) {
                if (this.ordersStatus.include?.length) { options.status_include = this.ordersStatus.include; }
                if (this.ordersStatus.map && Object.keys(this.ordersStatus.map).length) { options.status_map = this.ordersStatus.map; }
            }
            if (this.otherSources.includes(item.fingerprint)) { options.allow_other_source = true; }
            return options;
        },

        /* 建匯入工作。站上有另一個來源的資料時伺服器會先停下：問過店家再建，同一個來源只問一次（這一輪由頁面記著，之後由伺服器認得）。按取消回 null。
           只檢查（more.dry_run）不會寫入，所以不問，直接檢查；記在這一列，檢查結果寫正式匯入時會先問。不算店家答應過。 */
        async createImportJob(item, extras, more = {}) {
            const create = (allow = {}) => api(`${apiPath}/import-jobs`, { method: 'POST', data: { entity: item.entity, options: { ...this.importJobOptions(item, extras), ...more, ...allow } } });
            try {
                return await create();
            } catch (error) {
                if (error?.code !== 'ys_cwci_source_fingerprint_conflict' || this.otherSources.includes(item.fingerprint)) { throw error; }
            }
            if (more.dry_run) {
                item.otherSource = true;
                return create({ allow_other_source: true });
            }
            const agreed = await askDialog({
                title: '這個網站匯入過另一個來源的資料',
                text: '要另外匯入這個來源嗎？按「另外匯入」之後，這個來源再匯不會再問。兩邊的商品、訂單、優惠券、訂閱和卡片會分開記，不會互相覆蓋；同一個 Email 的會員是同一位，照這個網站現在的資料。如果是同一個舊站換了網址才打包的，請按「取消」，不然商品、訂單和訂閱都會多一份，兩筆訂閱都放行的話，顧客每期會被扣兩次。',
                ok: '另外匯入'
            });
            if (!agreed) { return null; }
            this.otherSources.push(item.fingerprint);
            this.saveState();
            return create();
        },

        renderRun() {
            const live = this.live();
            const stopped = live.find((item) => item.state === 'failed');
            const started = live.some((item) => !['ready', 'waiting'].includes(item.state));
            const note = flowRoot.querySelector('[data-ys-cwci-run-note]');
            note.textContent = this.running
                ? '匯入中，請不要關掉這一頁。不小心關掉，回來可以接著做。'
                : `會依序匯入${live.map((item) => `${this.nameOf(item)} ${formatCount(item.total)} 筆`).join('、')}。已匯入過的${this.mode === 'overwrite' ? '照舊站更新' : '只補空著的欄位'}。`;
            note.hidden = !this.running && started;
            this.runList.hidden = !started && !this.running;
            this.runList.innerHTML = live.map((item, index) => {
                const buttons = [];
                if (item.state === 'failed' && !this.running) {
                    buttons.push(this.button('run-retry', item.canContinue ? '執行下一批' : '再試一次', true), this.button('run-skip', '略過這一類，繼續'));
                }
                if (item.state === 'done' && item.importJobId && !this.running) { buttons.push(this.reportButton(item.importJobId, '匯入報告')); }
                return this.rowHtml(item, this.items.indexOf(item), {
                    meta: this.runMeta(item),
                    buttons: buttons.join(''),
                    jobId: item.importJobId || 0,
                    bar: item.state === 'running' ? this.barHtml(item, item.percent ?? null) : ''
                });
            }).join('');
            flowRoot.querySelector('[data-ys-cwci-run-actions]').hidden = this.running || (started && !!stopped);
        },

        runMeta(item) {
            if (item.state === 'running') {
                if (!item.processed) { return '準備中'; }
                return item.entity === 'products'
                    ? `已匯入 ${formatCount(item.processed)} 筆（含規格）`
                    : `第 ${formatCount(item.processed)}／${formatCount(item.total)} 筆`;
            }
            if (item.state === 'done') { return this.resultText(item); }
            if (item.state === 'skipped') { return '略過'; }
            if (item.state === 'failed') { return item.processed ? `停在第 ${formatCount(item.processed)}／${formatCount(item.total)} 筆` : (item.importJobId ? '停下來了' : '沒有開始'); }
            return `${formatCount(item.total)} 筆，等前面的匯完`;
        },

        async runItems() {
            if (this.running) { return; }
            this.running = true;
            this.syncEdit();
            const main = flowRoot.querySelector('[data-ys-cwci-main="run"]');
            setBusy(main, true);
            let stopped = false;
            let cancelled = false;
            for (const item of this.live()) {
                if (['done', 'skipped'].includes(item.state)) { continue; }
                item.state = 'running';
                item.message = '';
                if (!item.importJobId) { item.processed = 0; item.percent = null; } // 讀資料時的筆數不帶過來
                this.saveState();
                this.renderRun();
                try {
                    await this.importItem(item);
                    if (item.state === 'running') { item.state = 'done'; }
                    cancelled = item.state === 'ready'; // 問要不要另外匯入時按了取消：留在這一步，讀好的資料都還在
                } catch (error) {
                    item.state = 'failed';
                    item.message = errorText(error, '這一類沒有匯完，請再試一次。');
                    stopped = true;
                }
                this.saveState();
                if (stopped || cancelled) { break; }
                loadJobs(); // 下面的工作紀錄跟著換成「完成」
            }
            this.running = false;
            this.syncEdit();
            setBusy(main, false);
            await loadJobs();
            if (stopped) {
                this.renderRun();
                this.runList.querySelector('.ysca-btn--primary')?.focus();
                return;
            }
            if (cancelled) {
                this.renderRun();
                main.focus();
                return;
            }
            this.finish();
        },

        /* 一類匯到完。工作還沒結束的接著跑；結束了（失敗、過期）就重新準備再建一個。 */
        async importItem(item) {
            if (!item.importJobId) {
                if (!item.packageRef) {
                    item.exportJobId = 0;
                    await this.prepare(item);
                    if (item.state === 'empty') { return; }
                    item.state = 'running';
                    this.renderRun();
                }
                const importJob = await this.createImportJob(item);
                if (!importJob) { item.state = 'ready'; return; }
                item.importJobId = Number(importJob.id || 0);
                item.note = importJob.warning ? String(importJob.warning) : '';
                item.processed = 0;
                item.percent = null;
                this.saveState();
            }
            item.canContinue = true;
            const done = await this.runJobToEnd(item.importJobId, item);
            item.canContinue = false;
            const cursor = safeParse(done.cursor_json) || {};
            item.success = Number(done.success_count || 0);
            item.errors = Number(done.error_count || 0);
            item.skippedCount = Number(cursor.skipped || 0);
            if (cursor.note) { item.closing = String(cursor.note); }
            if (String(done.status) !== 'completed') {
                // 工作結束就刪套件：再試一次要重新準備。
                item.importJobId = 0;
                item.packageRef = '';
                throw new Error(done.stop_message || (done.status === 'cancelled' ? '這一類的匯入被取消了。' : '匯入失敗了，請看工作紀錄的匯入報告，再試一次。'));
            }
        },

        /* 一直跑到這個工作結束；有動靜就接著跑，兩分鐘沒動靜先停下。 */
        async runJobToEnd(jobId, item) {
            let last = '';
            let still = 0;
            for (;;) {
                const result = await api(`${apiPath}/jobs/${jobId}/run-next`, { method: 'POST' });
                const job = await getJob(jobId);
                this.progress(job, item);
                if (isTerminal(job.status)) {
                    // 只用讓工作結束的那一批的說明；這次沒有跑到（別的視窗在跑）的那一句不是原因。
                    return { ...job, stop_message: String(result?.status) === String(job.status) && typeof result.message === 'string' ? result.message : '' };
                }
                const now = `${job.status}|${job.processed_count}|${job.updated_at}`;
                still = now === last ? still + 1 : 0;
                last = now;
                if (still >= 60) { throw new Error('兩分鐘沒有動靜，先停下來了。請再按一次接著做。'); }
                await pause(still ? 2000 : 120);
            }
        },

        progress(job, item) {
            if (!item) { return; }
            item.processed = Number(job.processed_count || 0);
            const total = Number(job.total_count || 0) || (item.entity === 'products' ? 0 : Number(item.total || 0));
            item.percent = total > 0 ? Math.min(100, Math.round((item.processed / total) * 100)) : null;
            if (this.step === 'run') { this.renderRun(); } else { this.renderCheck(); }
            setStatus(`${this.nameOf(item)}已處理 ${item.processed} 筆`);
        },

        /* ── 5. 結果 ── */
        finish() {
            this.go('done');
            this.clearState();
        },

        resultText(item) {
            if (item.state === 'skipped') { return '略過'; }
            const parts = [`成功 ${formatCount(item.success)} 筆${item.entity === 'products' ? '（含規格）' : ''}`];
            if (Number(item.skippedCount || 0) > 0) { parts.push(`狀態沒有勾的 ${formatCount(item.skippedCount)} 筆`); }
            if (Number(item.errors || 0) > 0) { parts.push(`<span class="ys-cwci-bad">有問題 ${formatCount(item.errors)} 筆</span>`); }
            return parts.join('、');
        },

        resultRowHtml(item, index, single) {
            if (this.purpose === 'export') {
                const url = restLink(`/jobs/${Number(item.exportJobId)}/download`);
                const problems = Number(item.problems || 0);
                return this.rowHtml(item, index, {
                    meta: `<strong>${formatCount(item.total)}</strong> 筆${problems ? `、<span class="ys-cwci-bad">${formatCount(problems)} 筆有問題</span>` : ''}`,
                    badge: problems ? '<span class="ysca-badge ysca-badge--danger">需處理</span>' : '',
                    buttons: `<a class="ysca-btn${single ? ' ysca-btn--primary' : ''}" href="${escapeHtml(url)}">下載</a>${problems ? this.reportButton(item.exportJobId, '看有問題的') : ''}`,
                    jobId: problems ? item.exportJobId : 0
                });
            }
            // 有錯誤就標「需處理」（包括商品已匯入、舊說明軸卻清不掉的），摘要不會看起來全部成功。
            return this.rowHtml(item, index, {
                meta: this.resultText(item),
                badge: Number(item.errors || 0) > 0 ? '<span class="ysca-badge ysca-badge--danger">需處理</span>' : '',
                buttons: item.importJobId ? this.reportButton(item.importJobId, '匯入報告') : '',
                jobId: item.importJobId || 0
            });
        },

        renderDone() {
            const live = this.live();
            this.doneList.innerHTML = live.map((item) => this.resultRowHtml(item, this.items.indexOf(item), live.length === 1)).join('')
                || '<li class="ys-cwci-item"><div class="ys-cwci-item__meta">這次沒有匯入任何資料。</div></li>';
            const main = flowRoot.querySelector('[data-ys-cwci-main="done"]');
            main.classList.toggle('ysca-btn--primary', this.purpose !== 'export');
            if (this.purpose !== 'export') {
                const bad = live.some((item) => Number(item.errors || 0) > 0);
                setStatus(bad ? '匯入做完了，有幾筆要處理' : '匯入完成', bad ? '' : 'ok');
            }
        },

        restart() {
            this.clearState();
            this.items = [];
            this.ordersStatus = null;
            this.statusData = null;
            this.backup = '';
            this.sourceOptions = {};
            this.importExtras = {};
            this.otherSources = [];
            this.checkForm.reset(); // 匯入設定是上一次那批資料的，不帶到下一次
            this.checkForm.querySelector('[data-ys-cwci-rebuild-only]').hidden = true;
            this.form.querySelector('[data-ys-cwci-files]').value = '';
            this.go('choose');
        },

        /* 同樣的資料再匯一次：重新讀資料，訂單狀態與設定沿用剛才的。 */
        async again() {
            const agreed = await askDialog({
                title: '再匯入一次？',
                text: '會重新讀一次資料，照剛才的選擇再匯入。已匯入過的資料要怎麼處理：',
                ok: '再匯入一次',
                mode: this.mode
            });
            if (!agreed) { return; }
            if (this.purpose === 'import' && this.items.some((item) => !item.file && item.state !== 'dropped')) {
                this.restart();
                this.fieldError('files', '檔案要重新選一次。');
                return;
            }
            this.mode = agreed.mode === 'overwrite' ? 'overwrite' : 'skip';
            this.items = this.items.filter((item) => item.state !== 'dropped').map((item) => ({
                entity: item.entity, name: item.name, file: item.file, source: item.source, total: item.total, state: 'waiting'
            }));
            this.go('run');
            await this.runItems();
        },

        /* ── 中斷後接著做 ── */
        async boot(caps) {
            this.setCaps(caps);
            if (!Object.keys(FLOW_STEPS).includes(this.purpose)) { return; }
            this.go('choose', false);
            let saved = this.loadState();
            if (!saved) { this.clearState(); }
            let unfinished = [];
            try {
                const items = await api(`${apiPath}/jobs`);
                unfinished = (Array.isArray(items) ? items : [])
                    .filter((job) => !isTerminal(job.status))
                    .map((job) => ({ ...job, opts: safeParse(job.options_json) || {} }))
                    .filter((job) => job.opts.wizard);
            } catch (e) { /* 讀不到工作不阻擋 */ }
            const known = saved ? saved.items.some((item) => unfinished.some((job) => [item.exportJobId, item.importJobId].includes(Number(job.id)))) : false;
            if (saved && !known && Date.now() - Number(saved.ts || 0) > STATE_HOURS * 3600 * 1000) {
                this.clearState();
                saved = null;
            }
            if (!saved && !unfinished.length) { return; }
            this.pendingResume = { saved, unfinished };
            resumeCard.querySelector('[data-ys-cwci-resume-text]').textContent = this.resumeText(saved, unfinished);
            resumeCard.hidden = false;
            flowRoot.hidden = true;
        },

        resumeText(saved, unfinished) {
            const parts = [];
            if (saved) {
                const step = { choose: '選資料', check: '檢查資料', backup: '備份', run: '開始匯入', done: '結果' }[saved.step] || '';
                parts.push(`做到「${step}」`);
                const done = saved.items.filter((item) => item.state === 'done').map((item) => entityLabels[item.entity] || '');
                if (done.length) { parts.push(`${done.join('、')}已經匯完`); }
            }
            unfinished.forEach((job) => {
                parts.push(`${typeLabels[job.type] || ''}${entityLabels[job.entity] || ''}到第 ${formatCount(job.processed_count)} 筆`);
            });
            return `${parts.join('，')}。`;
        },

        async resume() {
            const { saved, unfinished } = this.pendingResume || {};
            this.pendingResume = null;
            resumeCard.hidden = true;
            flowRoot.hidden = false;
            if (saved) {
                this.setPurpose(saved.purpose);
                this.items = saved.items;
                this.mode = saved.mode === 'overwrite' ? 'overwrite' : 'skip';
                this.ordersStatus = saved.ordersStatus || null;
                this.sourceOptions = saved.sourceOptions || {};
                this.importExtras = saved.importExtras || {};
                this.otherSources = Array.isArray(saved.otherSources) ? saved.otherSources : [];
                this.backup = saved.backup || '';
                this.step = saved.step;
            } else {
                // 換了瀏覽器或清過紀錄：照伺服器上還沒做完的工作排出來。
                const importing = unfinished.filter((job) => job.type === 'import' && !job.opts.dry_run);
                const list = importing.length ? importing : unfinished.filter((job) => job.type === 'export');
                const purpose = FLOW_STEPS[list[0]?.opts.wizard] ? list[0].opts.wizard : (importing.length ? 'import' : 'export');
                this.setPurpose(purpose);
                this.mode = list[0]?.opts.mode === 'overwrite' ? 'overwrite' : 'skip';
                this.items = list.map((job) => ({
                    entity: String(job.entity), total: Number(job.total_count || 0), state: 'waiting',
                    exportJobId: job.type === 'export' ? Number(job.id) : 0,
                    importJobId: job.type === 'import' ? Number(job.id) : 0
                }));
                this.items.sort((a, b) => ENTITY_ORDER.indexOf(a.entity) - ENTITY_ORDER.indexOf(b.entity));
                this.step = importing.length ? 'run' : 'check';
                this.backup = importing.length ? 'skipped' : '';
                if (!this.items.length) { this.restart(); return; }
            }
            this.form.querySelectorAll('input[name="mode"]').forEach((input) => { input.checked = input.value === this.mode; });
            if (this.step === 'run') {
                this.go('run');
                if (this.items.some((item) => item.state === 'running' || item.importJobId)) { await this.runItems(); }
                return;
            }
            if (this.step === 'backup') {
                this.go('backup');
                toggleEntityOptions(this.checkForm, this.live().map((item) => item.entity));
                return;
            }
            this.items.forEach((item) => { if (item.state === 'reading') { item.state = item.packageRef ? 'ready' : 'waiting'; } });
            this.go('check');
            await this.check();
        },

        async discard() {
            const { unfinished = [] } = this.pendingResume || {};
            for (const job of unfinished) {
                try { await api(`${apiPath}/jobs/${Number(job.id)}/cancel`, { method: 'POST' }); } catch (e) { /* 不阻擋 */ }
            }
            this.pendingResume = null;
            resumeCard.hidden = true;
            flowRoot.hidden = false;
            this.restart();
            await loadJobs();
        },

        itemOf(button) { return this.items[Number(button.closest('[data-ys-cwci-item]')?.getAttribute('data-ys-cwci-item') ?? -1)]; }
    } : null;

    if (flow) {
        flow.form.addEventListener('change', (event) => {
            if (event.target.name === 'purpose') { flow.setPurpose(event.target.value); return; }
            flow.fieldError('entities', '');
            flow.fieldError('files', '');
            flow.syncChoose();
        });
        flow.form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (!flow.running && !flow.blocked) { flow.start(); }
        });
        flow.checkForm.addEventListener('submit', (event) => {
            event.preventDefault();
            if (!flow.running) { flow.confirmCheck(); }
        });
        // 「收件資料已在後台改好」只有填了要重建的訂閱才用得到。
        const rebuild = flow.checkForm.querySelector('[data-ys-cwci-rebuild]');
        rebuild.addEventListener('input', () => {
            flow.checkForm.querySelector('[data-ys-cwci-rebuild-only]').hidden = rebuild.value.trim() === '';
        });
        root.addEventListener('click', (event) => {
            const button = event.target.closest('[data-ys-cwci-act]');
            if (!button || button.disabled) { return; }
            const act = button.getAttribute('data-ys-cwci-act');
            const item = flow.itemOf(button);
            if (act === 'resume') { flow.resume(); return; }
            if (act === 'discard') { setBusy(button, true); flow.discard().finally(() => setBusy(button, false)); return; }
            if (flow.running) { return; }
            if (act === 'edit') { flow.clearState(); flow.go('choose'); }
            if (act === 'check-retry' && item) { item.state = 'waiting'; flow.check(); }
            if (act === 'drop' && item) { item.state = 'dropped'; item.message = ''; flow.saveState(); flow.afterCheck(); }
            if (act === 'dry-run' && item) { flow.dryRun(flow.items.indexOf(item)); }
            if (act === 'backup-skip') { flow.backedUp('skipped'); }
            if (act === 'run') { flow.runItems(); }
            if (act === 'run-retry' && item) { flow.runItems(); }
            if (act === 'run-skip' && item) { item.state = 'skipped'; item.message = ''; flow.runItems(); }
            if (act === 'restart') { flow.restart(); }
            if (act === 'again') { flow.again(); }
        });
        flow.boot(window.ysCwciAdmin.capabilities || {});
    }

    loadJobs();
    loadStorage();
    loadErrorLog();

    window.setInterval(() => {
        if (!document.hidden && !autoRunningJobId) {
            loadJobs();
        }
    }, 15000);
})();
