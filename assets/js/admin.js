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

    const capabilities = root.querySelector('[data-ys-cwci-capabilities]');
    const jobs = root.querySelector('[data-ys-cwci-jobs]');
    const uploadForm = root.querySelector('[data-ys-cwci-upload]');
    const uploadResult = root.querySelector('[data-ys-cwci-upload-result]');
    const statusText = root.querySelector('[data-ys-cwci-status-text]');
    // 0.8.0：SQL 備份不落地（直接下載、上傳還原）＋搬站檔案存放位置卡片
    const restoreForm = root.querySelector('[data-ys-cwci-restore]');
    const restoreResult = root.querySelector('[data-ys-cwci-restore-result]');
    const storageBody = root.querySelector('[data-ys-cwci-storage-body]');
    const backupDownloadUrl = `${restUrl}/backups/download?_wpnonce=${encodeURIComponent(window.ysCwciAdmin.nonce)}`;
    let backupDownloadedThisPage = false;

    let autoRunningJobId = null;

    const entityLabels = {
        customers: '客戶',
        products: '商品',
        orders: '訂單',
        subscriptions: '訂閱',
        coupons: '優惠券',
        all: '全部',
        field_summary: '匯入摘要'
    };

    /* 客戶、訂單匯出：帶上「生日 meta key」欄位（逗號分開）；訂單、訂閱匯出：帶上「門市欄位來源」（一行一組）。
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
        return options;
    };

    const typeLabels = {
        export: '匯出',
        import: '匯入',
        direct: '直接移轉',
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

    const setStatus = (message) => {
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

    const api = async (path, options = {}) => {
        const result = await window.wp.apiFetch({ path, ...options });
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'reconciliation_required') {
            throw new Error('匯入已暫停，請確認上一批結果後再重試。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'temperature_retry_required') {
            // 溫層寫入結果未證實：不在同一輪自動接著跑，請管理者再按一次（新的請求＝新程序）。
            throw new Error('溫層寫入結果未證實，這一批已停下。請按「執行下一批」換新程序用同參數重跑，會先重送同一筆溫層再往下匯入。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'meian_update_required') {
            // 新站的美安外掛太舊：訂單匯入沒有開工（還沒改任何訂單），不自動接著跑。工作與套件都留著。
            const detail = typeof result.message === 'string' ? result.message : '';
            throw new Error(detail || '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。更新後按「執行下一批」接著匯入。');
        }
        if (/\/jobs\/\d+\/run-next$/.test(path) && result?.status === 'import_gate_hold_rejected') {
            // 訂閱沒進匯入閘門：這一批停下交人工核對，不自動接著跑。伺服器的說明寫了那一筆有沒有移到垃圾桶。
            const detail = typeof result.message === 'string' ? result.message : '';
            throw new Error(detail || '有訂閱沒能進匯入閘門，這一批已停下。請看匯入報告裡 hold_rejected 那一列人工核對，再按「執行下一批」從下一列繼續。');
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
        const items = [
            {
                label: 'WooCommerce',
                enabled: !!data.woocommerce,
                ok: '可匯出',
                missing: '未啟用，只能使用匯入端'
            },
            {
                label: 'YS CART',
                enabled: !!data.ys_cart,
                ok: '可匯入',
                missing: '未啟用，只能使用 Woo 匯出'
            },
            {
                label: '同站直接移轉',
                enabled: !!data.can_direct_transfer,
                ok: '同站可用',
                missing: '跨站請使用 ZIP 匯出/匯入'
            }
        ];

        capabilities.innerHTML = items.map((item) => `
            <div class="ys-cwci-capability ${item.enabled ? 'is-ready' : 'is-muted'}">
                <span class="ys-cwci-capability__dot" aria-hidden="true"></span>
                <div>
                    <strong>${escapeHtml(item.label)}</strong>
                    <span>${escapeHtml(item.enabled ? item.ok : item.missing)}</span>
                </div>
            </div>
        `).join('');

        root.querySelectorAll('[data-ys-cwci-export]').forEach((button) => {
            button.disabled = !data.can_export;
        });
        if (uploadForm) {
            uploadForm.querySelectorAll('input, select, button').forEach((field) => {
                field.disabled = !data.can_import;
            });
        }
    };

    const loadCapabilities = () => api(`${apiPath}/capabilities`)
        .then((data) => {
            renderCapabilities(data);
            setStatus('狀態已更新');
        })
        .catch((error) => {
            capabilities.innerHTML = `<div class="ys-cwci-alert is-error">${escapeHtml(error.message || '無法讀取狀態。')}</div>`;
            setStatus('讀取狀態失敗');
        });

    const renderEmptyJobs = () => {
        jobs.innerHTML = `
            <div class="ys-cwci-empty">
                <span class="dashicons dashicons-database" aria-hidden="true"></span>
                <strong>目前沒有工作</strong>
                <span>建立匯出或匯入工作後，這裡會顯示批次進度。</span>
            </div>
        `;
    };

    // 上一次畫出的工作列表（JSON）。列表每 15 秒重新讀一次：資料沒變就不重畫。
    let renderedJobs = '';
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

        jobs.innerHTML = list.map((job) => {
            const status = String(job.status || 'pending');
            const progress = progressOf(job);
            const entity = entityLabels[job.entity] || job.entity || '未知';
            const type = typeLabels[job.type] || job.type || '工作';
            const processed = Number(job.processed_count || 0);
            const success = Number(job.success_count || 0);
            const errors = Number(job.error_count || 0);
            const active = !isTerminal(status);
            // 0.8.0：伺服器只回 package_available（不回路徑）；套件過期刪除後就不顯示下載
            const download = job.type === 'export' && job.package_available
                ? `<a class="ys-cwci-btn ys-cwci-btn--ghost ys-cwci-btn--sm" href="${escapeHtml(restUrl)}/jobs/${Number(job.id)}/download?_wpnonce=${encodeURIComponent(window.ysCwciAdmin.nonce)}">
                    <span class="dashicons dashicons-download" aria-hidden="true"></span>下載
                </a>`
                : '';
            // 做完的匯入工作一律看得到匯入報告（欄位摘要：已匯入、略過與原因），沒有錯誤也一樣。
            const hasReport = job.type === 'import' && isTerminal(status);
            const errorButton = errors > 0 || hasReport
                ? `<button type="button" class="ys-cwci-btn ys-cwci-btn--ghost ys-cwci-btn--sm" data-ys-cwci-errors="${Number(job.id)}">${hasReport ? '匯入報告' : '錯誤'}</button>`
                : '';

            return `
                <article class="ys-cwci-job ${active ? 'is-active' : ''}" data-job-id="${Number(job.id)}">
                    <div class="ys-cwci-job__main">
                        <div>
                            <div class="ys-cwci-job__title">
                                <strong>#${Number(job.id)} ${escapeHtml(type)}/${escapeHtml(entity)}</strong>
                                <span class="ys-cwci-badge ys-cwci-badge--${escapeHtml(status)}">${escapeHtml(statusLabels[status] || status)}</span>
                            </div>
                            <div class="ys-cwci-job__meta">
                                <span>已處理 ${processed}</span>
                                <span>成功 ${success}</span>
                                <span class="${errors > 0 ? 'is-danger' : ''}">錯誤 ${errors}</span>
                                <span>更新 ${escapeHtml(job.updated_at || '')}</span>
                            </div>
                        </div>
                        <div class="ys-cwci-job__actions">
                            ${download}
                            ${errorButton}
                            <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost ys-cwci-btn--sm" data-ys-cwci-run="${Number(job.id)}" ${canRun(status) ? '' : 'disabled'}>執行下一批</button>
                            <button type="button" class="ys-cwci-btn ys-cwci-btn--primary ys-cwci-btn--sm" data-ys-cwci-auto-run="${Number(job.id)}" ${canRun(status) ? '' : 'disabled'}>自動執行</button>
                        </div>
                    </div>
                    <div class="ys-cwci-progress" aria-label="工作進度">
                        <span style="width:${progress}%"></span>
                    </div>
                    <div class="ys-cwci-job__details" data-ys-cwci-job-details="${Number(job.id)}" hidden></div>
                </article>
            `;
        }).join('');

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
            jobs.innerHTML = `<div class="ys-cwci-alert is-error">${escapeHtml(error.message || '無法讀取工作。')}</div>`;
            setStatus('讀取工作失敗');
            return [];
        });

    /* ── 0.8.0 SQL 備份：直接下載到電腦（主機不留檔）；還原時上傳 .sql 並輸入 RESTORE ── */
    const showRestoreResult = (html) => {
        if (restoreResult) {
            restoreResult.hidden = false;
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
        root.querySelectorAll('[data-wz="backup"]').forEach((button) => {
            button.disabled = !open;
        });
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

    // 精靈的下載按鈕把結果寫在精靈的訊息區；手動模式寫在還原區塊下方。
    const showBackupDownloadResult = (link, html) => {
        const wizardBox = link && typeof link.closest === 'function' ? link.closest('[data-ys-cwci-wizard]') : null;
        const wizardLog = wizardBox ? wizardBox.querySelector('[data-wz-log]') : null;
        if (wizardLog) {
            wizardLog.hidden = false;
            wizardLog.innerHTML = html;
            return;
        }
        showRestoreResult(html);
    };

    const downloadBackup = async (link) => {
        if (backupDownloadBusy) {
            return;
        }
        backupDownloadBusy = true;
        setBackupGate(false);
        setBusy(link, true);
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
                throw new Error('下載的備份不完整（可能是伺服器產生備份時中途出錯），請再按一次「下載 SQL 備份」。');
            }
            saveBackupBlob(blob, backupFilename(response));
            setBackupGate(true);
            setStatus('SQL 備份下載完成，請確認瀏覽器已存好檔案');
            showBackupDownloadResult(link, '<strong>SQL 備份下載完成</strong><span>請確認瀏覽器已存好檔案；現在可以還原。</span>');
        } catch (error) {
            setBackupGate(false);
            const reason = (error && error.message) || '備份沒有下載成功。';
            setStatus(`備份沒有下載成功，還原仍然鎖住：${reason}`);
            showBackupDownloadResult(link, `<strong>備份沒有下載成功，還原仍然鎖住</strong><span>${escapeHtml(reason)}</span>`);
        } finally {
            backupDownloadBusy = false;
            setBusy(link, false);
        }
    };

    const restoreUpload = async (form) => {
        const data = new FormData(form);
        const file = data.get('backup');
        const confirmText = String(data.get('confirm') || '').trim();
        const submit = form.querySelector('[data-ys-cwci-restore-submit]');

        if (!backupDownloadedThisPage) {
            showRestoreResult('<strong>請先按「下載 SQL 備份」並等它下載完成，留一份目前的資料，再還原。</strong>');
            return;
        }
        if (!file || !file.name) {
            showRestoreResult('<strong>請選擇要還原的 SQL 備份檔。</strong>');
            return;
        }
        if (confirmText !== 'RESTORE') {
            showRestoreResult('<strong>請在確認欄輸入 RESTORE（全大寫）才能還原。</strong>');
            return;
        }
        if (!window.confirm(`還原會覆蓋目前資料庫資料。\n確定要用 ${file.name} 還原？`)) {
            setStatus('已取消還原');
            return;
        }

        data.set('confirm', 'RESTORE');
        setBusy(submit, true);
        setStatus('正在上傳並還原 SQL 備份');
        showRestoreResult('<strong>還原中，請不要關閉頁面…</strong>');
        try {
            const response = await fetch(`${restUrl}/backups/restore`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce },
                body: data
            });
            const result = await response.json();
            if (result.code) {
                throw new Error(result.message || '還原失敗。');
            }
            const tables = Number(result.restored?.tables || 0);
            const rows = Number(result.restored?.rows || 0);
            const warnings = Array.isArray(result.restored?.warnings) ? result.restored.warnings : [];
            showRestoreResult(`<strong>還原完成</strong><span>已換回 ${tables} 張資料表、${rows} 筆資料。請重新整理頁面確認資料；若被登出，請重新登入。</span>${warnings.map((warning) => `<span>${escapeHtml(String(warning))}</span>`).join('')}`);
            setStatus('還原完成');
            form.reset();
        } catch (error) {
            showRestoreResult(`<strong>還原失敗</strong><span>${escapeHtml(error.message || '請確認檔案是本外掛下載的完整備份。')}</span>`);
            setStatus(error.message || '還原失敗。');
        } finally {
            setBusy(submit, false);
        }
    };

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

    const renderStorage = (data) => {
        if (!storageBody) {
            return;
        }
        const diagnosis = data?.diagnosis || {};
        const placement = String(diagnosis.placement || 'blocked');
        const [title, desc] = storagePlacementText[placement] || storagePlacementText.blocked;
        const ttl = Number(data?.ttl_hours || 24);
        const legacy = data?.legacy || {};
        const legacyFiles = Number(legacy.files || 0) + Number(legacy.sql_files || 0);
        const parts = [`
            <article class="ys-cwci-backup">
                <div>
                    <strong>${escapeHtml(title)}</strong>
                    <span>${escapeHtml(desc)} 套件保存 ${ttl} 小時。</span>
                </div>
            </article>`];

        if (placement === 'blocked') {
            const reasons = [];
            const overrideCode = String(diagnosis.override || 'not_set');
            if (overrideCode !== 'not_set') {
                reasons.push(storageReasonText[overrideCode] || overrideCode);
            } else {
                reasons.push(storageReasonText[String(diagnosis.outside || '')] || String(diagnosis.outside || ''));
                reasons.push(storageReasonText[String(diagnosis.uploads || '')] || String(diagnosis.uploads || ''));
            }
            parts.push(`
                <div class="ys-cwci-alert is-error">
                    <strong>原因</strong>
                    ${reasons.filter(Boolean).map((reason) => `<span>${escapeHtml(reason)}</span>`).join('')}
                    <span>處理方式：在 wp-config.php 加上 define('YS_CWCI_PRIVATE_DIR', '網站根目錄外、已建好的資料夾'); 後按「重新檢查」（外掛會在那個資料夾裡建 ys-cwci-private 子資料夾，不動資料夾裡其他東西），或請主機商擋下上傳資料夾內的 .zip 讀取。</span>
                </div>`);
        }

        if (legacyFiles > 0) {
            parts.push(`
                <ul class="ys-cwci-guidance">
                    <li class="ys-cwci-guidance__warn">
                        <strong>上傳資料夾內還有舊版（0.7.x）留下的 ${legacyFiles} 個搬站檔案（約 ${escapeHtml(formatBytes(legacy.bytes))}）。</strong>
                        這些檔案可能被直接下載，建議立刻刪除。
                        <button type="button" class="ys-cwci-btn ys-cwci-btn--danger ys-cwci-btn--sm" data-ys-cwci-storage-purge>全部刪除</button>
                    </li>
                </ul>`);
        }
        if (Number(legacy.unmanaged || 0) > 0) {
            parts.push(`<ul class="ys-cwci-guidance"><li>舊資料夾裡另有 ${Number(legacy.unmanaged)} 個不是本外掛建立的檔案，不會自動刪除，請自行確認。</li></ul>`);
        }

        storageBody.innerHTML = parts.join('');
    };

    const loadStorage = () => api(`${apiPath}/storage/status`)
        .then((data) => {
            renderStorage(data);
            return data;
        })
        .catch((error) => {
            if (storageBody) {
                storageBody.innerHTML = `<div class="ys-cwci-alert is-error">${escapeHtml(error.message || '無法讀取檔案存放位置。')}</div>`;
            }
            return null;
        });

    const recheckStorage = async (button) => {
        setBusy(button, true);
        setStatus('重新檢查檔案存放位置');
        try {
            renderStorage(await api(`${apiPath}/storage/recheck`, { method: 'POST' }));
            setStatus('檔案存放位置已更新');
        } catch (error) {
            setStatus(error.message || '重新檢查失敗');
        } finally {
            setBusy(button, false);
        }
    };

    const purgeLegacyStorage = async (button) => {
        if (!window.confirm('確定要刪除舊版留下的所有搬站檔案與 SQL 備份？刪除後無法復原。')) {
            return;
        }
        setBusy(button, true);
        try {
            renderStorage(await api(`${apiPath}/storage/legacy-purge`, { method: 'POST' }));
            setStatus('舊版檔案已刪除');
        } catch (error) {
            setStatus(error.message || '刪除失敗');
            setBusy(button, false);
        }
    };

    const getJob = (id) => api(`${apiPath}/jobs/${id}`);

    const runNext = async (id, button) => {
        setBusy(button, true);
        setStatus(`#${id} 執行下一批`);
        try {
            await api(`${apiPath}/jobs/${id}/run-next`, { method: 'POST' });
            await loadJobs();
            setStatus(`#${id} 批次完成，狀態已更新`);
        } catch (error) {
            setStatus(error.message || `#${id} 執行失敗`);
        } finally {
            setBusy(button, false);
        }
    };

    const autoRun = async (id, button) => {
        if (autoRunningJobId) {
            setStatus(`已有 #${autoRunningJobId} 正在自動執行`);
            return;
        }

        autoRunningJobId = id;
        setBusy(button, true);
        setStatus(`#${id} 自動執行中`);

        try {
            for (let step = 0; step < 1000; step++) {
                await api(`${apiPath}/jobs/${id}/run-next`, { method: 'POST' });
                const job = await getJob(id);
                await loadJobs();
                setStatus(`#${id} ${statusLabels[job.status] || job.status}，已處理 ${Number(job.processed_count || 0)} 筆`);
                if (isTerminal(job.status)) {
                    break;
                }
                await pause(180);
            }
        } catch (error) {
            setStatus(error.message || `#${id} 自動執行中斷`);
        } finally {
            autoRunningJobId = null;
            setBusy(button, false);
            await loadJobs();
        }
    };

    /* 報告列的種類（伺服器的 entity 是單數）。 */
    const reportEntityLabels = {
        customer: '客戶', product: '商品', variant: '規格', order: '訂單', subscription: '訂閱', coupon: '優惠券', token: '卡片',
        field_summary: '匯入摘要', job: '工作', mail: '通知信', digital_file: '下載檔', backup_restore: '資料庫還原'
    };

    /* 匯入報告／錯誤：每列一句店家看得懂的話（伺服器組好的 text，不寫客戶個資），一頁 200 列可翻頁，整份可下載 CSV。 */
    const showErrors = async (id, button, page = 1) => {
        setBusy(button, true);
        const panel = root.querySelector(`[data-ys-cwci-job-details="${id}"]`);
        try {
            const result = await api(`${apiPath}/jobs/${id}/errors?page=${Math.max(1, Number(page) || 1)}`);
            const rows = Array.isArray(result?.rows) ? result.rows : [];
            const current = Math.max(1, Number(result?.page || 1));
            const pages = Math.max(1, Number(result?.pages || 1));
            const total = Math.max(0, Number(result?.total ?? rows.length));
            if (panel) {
                panel.hidden = false;
                const lines = rows.length
                    ? rows.map((row) => `<div class="ys-cwci-error-line"><strong>${escapeHtml(reportEntityLabels[row.entity] || entityLabels[row.entity] || row.entity || '工作')} ${escapeHtml(row.source_id || '')}</strong><span>${escapeHtml(row.text || row.message || '')}</span></div>`).join('')
                    : '<div class="ys-cwci-error-line">沒有回傳錯誤內容。</div>';
                const pagerButton = (attrs, label) => `<button type="button" class="ys-cwci-btn ys-cwci-btn--ghost ys-cwci-btn--sm" ${attrs}>${label}</button>`;
                const pager = `<div class="ys-cwci-report-pager"><span>共 ${total} 列${pages > 1 ? `，第 ${current}／${pages} 頁` : ''}</span>`
                    + (current > 1 ? pagerButton(`data-ys-cwci-errors-page="${Number(id)}" data-page="${current - 1}"`, '上一頁') : '')
                    + (current < pages ? pagerButton(`data-ys-cwci-errors-page="${Number(id)}" data-page="${current + 1}"`, '下一頁') : '')
                    + (total > 0 ? pagerButton(`data-ys-cwci-errors-csv="${Number(id)}"`, '下載 CSV') : '')
                    + '</div>';
                panel.innerHTML = pager + lines;
            }
        } catch (error) {
            setStatus(error.message || `#${id} 讀取錯誤失敗`);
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
            setStatus(`#${id} 匯入報告已存成 CSV（${Number(result.rows || 0)} 列）`);
        } catch (error) {
            setStatus(error.message || `#${id} 下載匯入報告失敗`);
        } finally {
            setBusy(button, false);
        }
    };

    root.addEventListener('click', (event) => {
        const exportButton = event.target.closest('[data-ys-cwci-export]');
        const runButton = event.target.closest('[data-ys-cwci-run]');
        const autoRunButton = event.target.closest('[data-ys-cwci-auto-run]');
        const refreshButton = event.target.closest('[data-ys-cwci-refresh]');
        const errorButton = event.target.closest('[data-ys-cwci-errors]');
        const errorPageButton = event.target.closest('[data-ys-cwci-errors-page]');
        const errorCsvButton = event.target.closest('[data-ys-cwci-errors-csv]');
        const backupDownloadLink = event.target.closest('[data-ys-cwci-backup-download], [data-wz-backup-download]');
        const storageRecheckButton = event.target.closest('[data-ys-cwci-storage-recheck]');
        const storagePurgeButton = event.target.closest('[data-ys-cwci-storage-purge]');

        if (exportButton) {
            const entity = exportButton.getAttribute('data-ys-cwci-export');
            setBusy(exportButton, true);
            setStatus(`建立 ${entityLabels[entity] || entity} 匯出工作`);
            api(`${apiPath}/export-jobs`, {
                method: 'POST',
                data: { entity, options: exportOptions(entity) }
            }).then((job) => {
                const jobId = Number(job?.id || 0);
                setStatus(`${entityLabels[entity] || entity} 匯出工作已建立，開始自動執行`);
                return loadJobs().then(() => {
                    if (jobId > 0) {
                        return autoRun(jobId, exportButton);
                    }
                    return undefined;
                });
            }).catch((error) => {
                setStatus(error.message || '建立匯出工作失敗');
            }).finally(() => {
                setBusy(exportButton, false);
            });
        }

        if (runButton) {
            runNext(Number(runButton.getAttribute('data-ys-cwci-run')), runButton);
        }

        if (autoRunButton) {
            autoRun(Number(autoRunButton.getAttribute('data-ys-cwci-auto-run')), autoRunButton);
        }

        if (refreshButton) {
            setBusy(refreshButton, true);
            Promise.all([loadCapabilities(), loadJobs(), loadStorage()]).finally(() => setBusy(refreshButton, false));
        }

        if (errorButton) {
            showErrors(Number(errorButton.getAttribute('data-ys-cwci-errors')), errorButton);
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
            downloadBackup(backupDownloadLink);
        }

        if (storageRecheckButton) {
            recheckStorage(storageRecheckButton);
        }

        if (storagePurgeButton) {
            purgeLegacyStorage(storagePurgeButton);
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

    /* 0.8.0 手動模式：各資料類型自己的匯入選項（訂閱乾跑與運送方式對照、訂單歷史未付單、客戶與訂單的生日禮與保留新站改過的地址、商品溫層對照）。上傳端點用不到，送出前先拿掉。 */
    const manualImportOptions = (data, entity) => {
        const extras = {};
        const dryRun = data.get('dry_run');
        const cancelUnpaid = data.get('cancel_unpaid_history');
        const issueBirthdayGift = data.get('issue_birthday_gift');
        const keepNewSiteAddress = data.get('keep_new_site_address');
        const layerText = String(data.get('temperature_layer_map') || '');
        const shippingText = String(data.get('shipping_method_map') || '');
        const rebuildText = String(data.get('rebuild_subscriptions') || '');
        const fulfillmentDone = data.get('fulfillment_done');
        ['dry_run', 'cancel_unpaid_history', 'issue_birthday_gift', 'keep_new_site_address', 'temperature_layer_map', 'shipping_method_map', 'rebuild_subscriptions', 'fulfillment_done'].forEach((key) => data.delete(key));
        if (entity === 'subscriptions' && dryRun) { extras.dry_run = true; }
        if (entity === 'subscriptions') {
            const shippingMap = parsePairs(shippingText);
            if (Object.keys(shippingMap).length) { extras.shipping_method_map = shippingMap; }
            /* 照這份套件重建：YS CART 訂閱編號，用逗號、空白或換行分開；不是正整數的略過，伺服器端會再過濾一次。 */
            const rebuild = rebuildText.split(/[\s,，、]+/).filter((part) => /^[1-9][0-9]{0,9}$/.test(part)).map(Number);
            if (rebuild.length) {
                extras.rebuild_subscriptions = [...new Set(rebuild)];
                if (fulfillmentDone) { extras.fulfillment_done = true; }
            }
        }
        if (entity === 'orders' && cancelUnpaid) { extras.cancel_unpaid_history = true; }
        if (['customers', 'orders'].includes(entity) && issueBirthdayGift) { extras.issue_birthday_gift = true; }
        if (['customers', 'orders'].includes(entity) && keepNewSiteAddress) { extras.keep_new_site_address = true; }
        if (entity === 'products') {
            const map = parsePairs(layerText);
            if (Object.keys(map).length) { extras.temperature_layer_map = map; }
        }
        return extras;
    };

    /* 一行一組「鍵=值」；格式不對的行略過，伺服器端會再過濾一次。 */
    const parsePairs = (text) => {
        const map = {};
        String(text || '').split(/\r?\n/).forEach((line) => {
            const parts = line.split('=').map((part) => String(part || '').trim());
            if (parts.length === 2 && parts[0] && parts[1]) { map[parts[0]] = parts[1]; }
        });
        return map;
    };

    /* v0.7.0 手動模式：建立匯入工作（含 mode 與訂單狀態選項） */
    const manualCreateImport = (entity, fileInfo, mode, statusSel, button, extras = {}) => {
        const options = {
            ...extras,
            package_ref: fileInfo.package_ref, // 0.8.0：不透明代號，伺服器端再對照實際位置
            source_fingerprint: fileInfo.fingerprint,
            mode: mode === 'overwrite' ? 'overwrite' : 'skip'
        };
        if (entity === 'orders' && statusSel) {
            if (Array.isArray(statusSel.include) && statusSel.include.length) { options.status_include = statusSel.include; }
            if (statusSel.map && Object.keys(statusSel.map).length) { options.status_map = statusSel.map; }
        }
        setStatus('建立匯入工作');
        return api(`${apiPath}/import-jobs`, { method: 'POST', data: { entity, options } })
            .then((job) => {
                const jobId = Number(job?.id || 0);
                const warning = job?.warning ? `。${String(job.warning)}` : '';
                setStatus(`${entityLabels[entity] || entity} 匯入工作已建立，開始自動執行${warning}`);
                return loadJobs().then(() => (jobId > 0 ? autoRun(jobId, button) : undefined));
            });
    };

    /* v0.7.0 手動模式：訂單狀態選擇（預設全選；未對應狀態詢問對應） */
    const manualRenderStatusPicker = (data, fileInfo, mode, extras = {}) => {
        if (!uploadResult) { return; }
        const statuses = Array.isArray(data.statuses) ? data.statuses : [];
        const ysStatuses = Array.isArray(data.ys_statuses) ? data.ys_statuses : [];
        const options = ysStatuses.map((s) => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
        const rows = statuses.map((row) => {
            const status = String(row.status || '');
            const mapped = row.mapped_to ? String(row.mapped_to) : '';
            const mapCell = mapped
                ? `<span class="ys-cwci-status-pick__map">→ ${escapeHtml(mapped)}</span>`
                : `<span class="ys-cwci-status-pick__map is-unmapped">⚠ 未對應，請選擇：</span>
                   <select data-manual-map="${escapeHtml(status)}">${options}</select>`;
            return `
                <li class="ys-cwci-status-pick__row ${mapped ? '' : 'is-unmapped-row'}">
                    <label>
                        <input type="checkbox" data-manual-st value="${escapeHtml(status)}" checked>
                        <strong>${escapeHtml(status)}</strong>
                        <span class="ys-cwci-status-pick__count">${Number(row.count || 0)} 筆</span>
                    </label>
                    ${mapCell}
                </li>`;
        }).join('');
        uploadResult.hidden = false;
        uploadResult.innerHTML = `
            <div class="ys-cwci-status-pick">
                <strong>選擇要匯入的訂單狀態（預設全選）</strong>
                <ul>${rows}</ul>
                <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-manual-import>確認並開始匯入</button>
            </div>`;
        const confirmButton = uploadResult.querySelector('[data-ys-cwci-manual-import]');
        confirmButton.addEventListener('click', () => {
            const boxes = Array.from(uploadResult.querySelectorAll('[data-manual-st]'));
            const checked = boxes.filter((box) => box.checked).map((box) => String(box.value));
            const include = (checked.length === boxes.length) ? [] : checked; // 全選＝不過濾
            const map = {};
            uploadResult.querySelectorAll('[data-manual-map]').forEach((select) => {
                map[String(select.getAttribute('data-manual-map'))] = String(select.value);
            });
            uploadResult.innerHTML = '<strong>開始匯入…</strong>';
            manualCreateImport('orders', fileInfo, mode, { include, map }, confirmButton, extras)
                .catch((error) => {
                    uploadResult.textContent = error.message || '匯入失敗。';
                    setStatus(error.message || '匯入工作建立失敗');
                });
        }, { once: true });
    };

    /* 0.8.0：選了哪種資料類型，就只顯示那種的匯入選項（屬性可以用空格列多種） */
    const toggleEntityOptions = (form) => {
        const entity = String(form.querySelector('select[name="entity"]')?.value || '');
        form.querySelectorAll('[data-ys-cwci-entity-only]').forEach((node) => {
            node.hidden = !String(node.getAttribute('data-ys-cwci-entity-only') || '').split(' ').includes(entity);
        });
    };

    if (uploadForm) {
        toggleEntityOptions(uploadForm);
        uploadForm.querySelector('select[name="entity"]')?.addEventListener('change', () => toggleEntityOptions(uploadForm));
        uploadForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const data = new FormData(uploadForm);
            const entity = data.get('entity');
            const mode = String(data.get('mode') || 'skip'); // v0.7.0 覆蓋/忽略
            data.delete('mode'); // upload 端點不需要
            const extras = manualImportOptions(data, entity);
            const submitButton = uploadForm.querySelector('button[type="submit"]');

            setBusy(submitButton, true);
            setStatus('上傳套件並檢查 manifest');
            if (uploadResult) {
                uploadResult.hidden = false;
                uploadResult.textContent = '上傳中...';
            }

            fetch(`${restUrl}/packages/upload`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce },
                body: data
            })
                .then((response) => response.json())
                .then((packageInfo) => {
                    if (packageInfo.code) {
                        throw new Error(packageInfo.message || '上傳失敗。');
                    }

                    if (uploadResult) {
                        uploadResult.innerHTML = `
                            <strong>套件已就緒</strong>
                            <span>${escapeHtml(entityLabels[packageInfo.manifest?.entity] || packageInfo.manifest?.entity || entityLabels[entity] || entity)}，來源：${escapeHtml(packageInfo.manifest?.source?.site_url || '來源網站')}</span>
                        `;
                    }

                    const fileInfo = {
                        package_ref: String(packageInfo.package_ref || ''),
                        fingerprint: packageInfo.manifest.source.site_url_hash
                    };

                    // v0.7.0：訂單先列出狀態供勾選（預設全選），未對應狀態詢問對應後才匯入。
                    if (entity === 'orders') {
                        setStatus('掃描套件內的訂單狀態');
                        return api(`${apiPath}/packages/order-statuses`, {
                            method: 'POST',
                            data: { package_ref: fileInfo.package_ref }
                        }).then((statusData) => {
                            const list = Array.isArray(statusData.statuses) ? statusData.statuses : [];
                            if (!list.length) {
                                return manualCreateImport(entity, fileInfo, mode, null, submitButton, extras);
                            }
                            manualRenderStatusPicker(statusData, fileInfo, mode, extras);
                            setStatus('請選擇要匯入的訂單狀態');
                            return undefined;
                        });
                    }

                    return manualCreateImport(entity, fileInfo, mode, null, submitButton, extras);
                })
                .catch((error) => {
                    if (uploadResult) {
                        uploadResult.textContent = error.message || '匯入失敗。';
                    }
                    setStatus(error.message || '匯入工作建立失敗');
                })
                .finally(() => {
                    setBusy(submitButton, false);
                });
        });
    }

        /* ─────────────────────────────────────────────
       v0.6.0 精靈模式（步驟式引導）＋ 模式切換
       v0.7.0 中斷繼續、全部重試（覆蓋/忽略）、訂單狀態選擇與未對應詢問
       手動模式 = 既有工程化 UI（上方全部程式不動）。
       ───────────────────────────────────────────── */

    const MODE_KEY = 'ys_cwci_mode';
    const STATE_KEY = 'ys_cwci_wizard_state';
    const modeTabs = root.querySelectorAll('[data-ys-cwci-mode]');
    const modePanels = root.querySelectorAll('[data-ys-cwci-mode-panel]');

    const safeParse = (raw) => {
        try { const v = JSON.parse(String(raw || '')); return (v && typeof v === 'object') ? v : null; } catch (e) { return null; }
    };

    const applyMode = (mode) => {
        const target = mode === 'manual' ? 'manual' : 'wizard';
        modePanels.forEach((panel) => {
            panel.hidden = panel.getAttribute('data-ys-cwci-mode-panel') !== target;
        });
        modeTabs.forEach((tab) => {
            tab.classList.toggle('is-active', tab.getAttribute('data-ys-cwci-mode') === target);
            tab.setAttribute('aria-selected', tab.getAttribute('data-ys-cwci-mode') === target ? 'true' : 'false');
        });
        try { window.localStorage.setItem(MODE_KEY, target); } catch (e) { /* storage 不可用就不記憶 */ }
    };

    modeTabs.forEach((tab) => {
        tab.addEventListener('click', () => applyMode(tab.getAttribute('data-ys-cwci-mode')));
    });

    const wizardRoot = root.querySelector('[data-ys-cwci-wizard]');
    const wizard = wizardRoot ? {
        rail: wizardRoot.querySelector('[data-ys-cwci-wizard-rail]'),
        panel: wizardRoot.querySelector('[data-ys-cwci-wizard-panel]'),
        actions: wizardRoot.querySelector('[data-ys-cwci-wizard-actions]'),
        title: root.querySelector('[data-ys-cwci-wizard-title]'),
        steps: [],
        index: 0,
        caps: null,
        results: {},        // entity -> { success, errors, skippedCount, downloadUrl, skipped }
        running: false,
        autopilot: false,   // v0.7.0 全部重試自動逐步
        retryMode: 'skip',  // v0.7.0 忽略已匯入(skip) / 覆蓋已匯入(overwrite)
        ordersStatus: null, // v0.7.0 訂單狀態選擇 { include:[], map:{} }
        pendingResume: null,
        _statusResolve: null,

        /* ── v0.7.0 進度持久化（中斷繼續） ── */
        saveState() {
            try {
                window.localStorage.setItem(STATE_KEY, JSON.stringify({
                    v: 1, flow: this.flow, index: this.index, results: this.results,
                    retryMode: this.retryMode, ordersStatus: this.ordersStatus, ts: Date.now()
                }));
            } catch (e) { /* 無 storage 不阻擋 */ }
        },
        clearState() {
            try { window.localStorage.removeItem(STATE_KEY); } catch (e) { /* noop */ }
        },
        loadState() {
            try {
                const obj = safeParse(window.localStorage.getItem(STATE_KEY));
                return (obj && obj.v === 1) ? obj : null;
            } catch (e) { return null; }
        },

        boot(caps) {
            this.caps = caps;
            const flow = caps.can_direct_transfer ? 'direct' : (caps.can_export ? 'export' : (caps.can_import ? 'import' : 'none'));
            this.flow = flow;
            if (this.title) {
                this.title.textContent = {
                    direct: '同站搬家精靈（WooCommerce → YS CART）',
                    export: '匯出精靈（來源站：打包 WooCommerce 資料）',
                    import: '匯入精靈（目標站：匯入套件到 YS CART）',
                    none: '此網站沒有 WooCommerce 也沒有 YS CART'
                }[flow];
            }
            this.steps = this.buildSteps(flow);
            this.index = 0;
            this.render();
        },

        /* v0.7.0 開機掃描：localStorage 進度 + 未完成的精靈工作 → 顯示「繼續上次進度」 */
        async bootWithResume(caps) {
            this.boot(caps);
            let saved = this.loadState();
            if (saved && saved.flow !== this.flow) { saved = null; }
            let unfinished = [];
            try {
                const items = await api(`${apiPath}/jobs`);
                unfinished = (Array.isArray(items) ? items : [])
                    .filter((job) => !isTerminal(job.status))
                    .map((job) => ({ ...job, opts: safeParse(job.options_json) || {} }))
                    .filter((job) => job.opts.wizard);
            } catch (e) { /* 讀不到工作不阻擋精靈 */ }
            if (saved || unfinished.length) {
                this.pendingResume = { saved, unfinished };
                this.render();
            }
        },

        buildSteps(flow) {
            const entitySteps = (kind) => ['customers', 'products', 'orders'].map((entity) => ({
                key: `${kind}-${entity}`, title: `${entityLabels[entity]}`, kind, entity, skippable: true
            }));
            if (flow === 'direct') {
                return [
                    { key: 'env', title: '環境檢查', kind: 'env' },
                    { key: 'backup', title: 'SQL 備份', kind: 'backup', skippable: true },
                    ...entitySteps('direct'),
                    { key: 'done', title: '完成', kind: 'done' }
                ];
            }
            if (flow === 'export') {
                return [
                    { key: 'env', title: '環境檢查', kind: 'env' },
                    ...entitySteps('export'),
                    { key: 'done', title: '完成', kind: 'done' }
                ];
            }
            if (flow === 'import') {
                return [
                    { key: 'env', title: '環境檢查', kind: 'env' },
                    { key: 'backup', title: 'SQL 備份', kind: 'backup', skippable: true },
                    ...entitySteps('import'),
                    { key: 'done', title: '完成', kind: 'done' }
                ];
            }
            return [{ key: 'env', title: '環境檢查', kind: 'env' }];
        },

        render() {
            const step = this.steps[this.index];
            this.rail.innerHTML = this.steps.map((s, i) => `
                <li class="ys-cwci-wizard__step ${i === this.index ? 'is-current' : ''} ${i < this.index ? 'is-done' : ''}">
                    <span class="ys-cwci-wizard__num">${i < this.index ? '✓' : i + 1}</span>
                    <span>${escapeHtml(s.title)}</span>
                </li>
            `).join('');
            this.renderPanel(step);
            this.renderActions(step);
        },

        renderActions(step) {
            const last = this.index >= this.steps.length - 1;
            const parts = [];
            if (this.index > 0 && !this.running) {
                parts.push('<button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="prev">上一步</button>');
            }
            if (step.skippable && !this.running) {
                parts.push('<button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="skip">略過</button>');
            }
            if (!last && !this.running && step.kind === 'env') {
                parts.push('<button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-wz="next">開始 →</button>');
            }
            this.actions.innerHTML = parts.join('');
        },

        /* v0.7.0 覆蓋/忽略 radio（direct / import 步驟用） */
        modeRadioHtml(step) {
            const name = `wz-mode-${step.key}`;
            const skipChecked = this.retryMode !== 'overwrite' ? 'checked' : '';
            const overChecked = this.retryMode === 'overwrite' ? 'checked' : '';
            const overLabel = step.entity === 'products' ? '覆蓋已匯入（以套件資料更新；新站改過的商品欄位保留）' : '覆蓋已匯入（以套件資料更新）';
            return `
                <fieldset class="ys-cwci-wizard__mode">
                    <legend>已匯入過的資料</legend>
                    <label><input type="radio" name="${name}" data-wz-mode value="skip" ${skipChecked}> 忽略已匯入（不更動既有資料）</label>
                    <label><input type="radio" name="${name}" data-wz-mode value="overwrite" ${overChecked}> ${overLabel}</label>
                </fieldset>${['customers', 'products', 'orders'].includes(step.entity) ? `
                <p class="ys-cwci-wizard__desc">忽略已匯入：已經匯入過的不照套件更新，只補新站空著的部分，新的照建。覆蓋已匯入：照這份套件更新已經匯入過的資料（新站改過的地方照各類的規則保留）。測試匯入後再匯一次（例如正式切換當天），會員、商品、訂單都要選「覆蓋已匯入」，舊站後來退款、完成的訂單才會跟著更新。</p>` : ''}${step.entity === 'products' ? `
                <p class="ys-cwci-wizard__desc">這一版之前匯入的商品還沒有紀錄，第一次「覆蓋已匯入」會全部照舊站寫，新站改過的也會蓋掉；之後再匯入才會保留。新站開賣之後不要再用「覆蓋已匯入」匯商品，庫存會改回舊站的數字。</p>` : ''}`;
        },

        panelMode() {
            const checked = this.panel.querySelector('[data-wz-mode]:checked');
            return checked ? String(checked.value) : 'skip';
        },

        renderPanel(step) {
            const p = this.panel;
            if (step.kind === 'env') {
                const c = this.caps;
                const row = (label, on, okText, noText) => `
                    <div class="ys-cwci-capability ${on ? 'is-ready' : 'is-muted'}">
                        <span class="ys-cwci-capability__dot" aria-hidden="true"></span>
                        <div><strong>${escapeHtml(label)}</strong><span>${escapeHtml(on ? okText : noText)}</span></div>
                    </div>`;
                const flowDesc = {
                    direct: '本站同時有 WooCommerce 與 YS CART：精靈會依「客戶 → 商品 → 訂單」順序，逐項匯出並直接匯入本站。可重複執行，已搬過的資料不會重複。',
                    export: '本站只有 WooCommerce：精靈會逐項打包成 ZIP 套件，完成後請下載並到目標站（裝有 YS CART）以匯入精靈上傳。',
                    import: '本站只有 YS CART：請準備來源站匯出的 ZIP 套件，精靈會依正確順序引導你逐項上傳匯入。可依序匯入多個不同來源站的套件 — 訂單以「來源站＋來源單號」辨識，不會互相覆蓋。',
                    none: '此網站偵測不到 WooCommerce 或 YS CART，無法使用搬家功能。'
                }[this.flow];
                const resume = this.pendingResume;
                const resumeHtml = resume ? `
                    <div class="ys-cwci-resume" data-wz-resume>
                        <strong><span class="dashicons dashicons-backup" aria-hidden="true"></span> 偵測到上次中斷的搬家進度</strong>
                        <span>${resume.saved ? `上次停在第 ${Number(resume.saved.index || 0) + 1} 步` : ''}${resume.unfinished.length ? `${resume.saved ? '，' : ''}未完成工作：${resume.unfinished.map((job) => `#${Number(job.id)} ${escapeHtml(typeLabels[job.type] || job.type)}${escapeHtml(entityLabels[job.entity] || job.entity)}（已處理 ${Number(job.processed_count || 0)} 筆）`).join('、')}` : ''}</span>
                        <div class="ys-cwci-actions">
                            <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-wz="resume">繼續上次進度</button>
                            <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="discard">放棄並重新開始</button>
                        </div>
                    </div>` : '';
                p.innerHTML = `
                    ${resumeHtml}
                    <div class="ys-cwci-capabilities">
                        ${row('WooCommerce', !!c.woocommerce, '可匯出', '未啟用')}
                        ${row('YS CART', !!c.ys_cart, '可匯入', '未啟用')}
                        ${row('同站直接移轉', !!c.can_direct_transfer, '可用', '不可用')}
                    </div>
                    <p class="ys-cwci-wizard__desc">${escapeHtml(flowDesc)}</p>`;
                return;
            }
            if (step.kind === 'backup') {
                // 0.8.0：備份直接下載到電腦，主機上不留檔；還原要在「手動模式」上傳這份檔案並輸入 RESTORE。
                p.innerHTML = `
                    <p class="ys-cwci-wizard__desc">匯入會寫入資料庫。<strong>強烈建議先下載一份 SQL 備份到你的電腦</strong>（主機上不會留下備份檔）。若結果不符預期，可到「手動模式」上傳這份備份並輸入 RESTORE 還原。</p>
                    <div class="ys-cwci-actions">
                        <a class="ys-cwci-btn ys-cwci-btn--primary" href="${escapeHtml(backupDownloadUrl)}" data-wz-backup-download>
                            <span class="dashicons dashicons-database-export" aria-hidden="true"></span> 下載 SQL 備份
                        </a>
                        <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="backup" ${backupDownloadedThisPage ? '' : 'disabled'}>已存好備份，下一步</button>
                    </div>
                    <div class="ys-cwci-wizard__log" data-wz-log hidden></div>`;
                return;
            }
            if (step.kind === 'direct' || step.kind === 'export' || step.kind === 'import') {
                const verb = { direct: '匯出並匯入', export: '匯出打包', import: '上傳並匯入' }[step.kind];
                const uploadField = step.kind === 'import'
                    ? `<label class="ys-cwci-field"><span>選擇 ${escapeHtml(entityLabels[step.entity])}套件（ZIP）</span><input type="file" accept=".zip" data-wz-file></label>`
                    : '';
                const modeField = step.kind !== 'export' ? this.modeRadioHtml(step) : '';
                const crossSiteNote = (step.kind === 'import' && step.entity === 'orders')
                    ? '<p class="ys-cwci-wizard__desc">可依序匯入多個不同來源站的訂單套件 — 系統以「來源站＋來源單號」辨識，不同站的同號訂單不會互相覆蓋。</p>'
                    : '';
                const statusNote = (step.entity === 'orders' && step.kind !== 'export')
                    ? '<p class="ys-cwci-wizard__desc">開始後會先列出套件內的訂單狀態供勾選（預設全選）；無法自動對應的狀態會詢問要對應到哪個 YS CART 狀態。</p>'
                    : '';
                p.innerHTML = `
                    <p class="ys-cwci-wizard__desc">第 ${this.index + 1} 步：${verb}「${escapeHtml(entityLabels[step.entity])}」。${step.kind === 'direct' ? '已存在的資料依下方選項處理。' : ''}</p>
                    ${crossSiteNote}
                    ${statusNote}
                    ${uploadField}
                    ${modeField}
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-wz="run-entity">
                        <span class="dashicons dashicons-controls-play" aria-hidden="true"></span> 開始${verb}
                    </button>
                    <div class="ys-cwci-wizard__progress" data-wz-progress hidden>
                        <div class="ys-cwci-progress"><span style="width:0%" data-wz-bar></span></div>
                        <p data-wz-progress-text>準備中…</p>
                    </div>
                    <div data-wz-status-wrap></div>
                    <div class="ys-cwci-wizard__log" data-wz-log hidden></div>`;
                return;
            }
            if (step.kind === 'done') {
                // 工作有錯誤就標「需處理」（包括商品已匯入、舊說明軸卻清不掉的列），摘要不會看起來全部成功。
                const rows = Object.entries(this.results).map(([entity, r]) => `
                    <li>
                        <strong>${escapeHtml(entityLabels[entity] || entity)}</strong>：
                        ${r.skipped ? '已略過' : `成功 ${Number(r.success || 0)} 筆、錯誤 ${Number(r.errors || 0)} 筆${Number(r.skippedCount || 0) > 0 ? `、狀態略過 ${Number(r.skippedCount)} 筆` : ''}`}
                        ${r.downloadUrl ? ` · <a href="${escapeHtml(r.downloadUrl)}">下載套件</a>` : ''}
                        ${Number(r.errors || 0) > 0 ? ' · 需處理，詳見手動模式工作紀錄' : ''}
                    </li>`).join('');
                const wooNote = (this.caps && this.caps.woocommerce && this.flow !== 'export')
                    ? '<li class="ys-cwci-guidance__warn"><strong>WooCommerce 仍啟用：</strong>驗證資料無誤後請停用 WooCommerce，再依「搬家指引」調整商品網址前綴。</li>'
                    : '';
                const retryHtml = this.flow !== 'export' ? `
                    <fieldset class="ys-cwci-wizard__mode">
                        <legend>全部重試 — 已匯入過的資料</legend>
                        <label><input type="radio" name="wz-retry-mode" data-wz-retry-mode value="skip" ${this.retryMode !== 'overwrite' ? 'checked' : ''}> 忽略已匯入</label>
                        <label><input type="radio" name="wz-retry-mode" data-wz-retry-mode value="overwrite" ${this.retryMode === 'overwrite' ? 'checked' : ''}> 覆蓋已匯入</label>
                    </fieldset>` : '';
                p.innerHTML = `
                    <p class="ys-cwci-wizard__desc"><strong>${this.flow === 'export' ? '打包完成！' : '搬家完成！'}</strong></p>
                    <ul class="ys-cwci-guidance">${rows || '<li>本次沒有執行任何項目。</li>'}${wooNote}</ul>
                    ${retryHtml}
                    <div class="ys-cwci-actions">
                        ${this.flow !== 'export' ? '<button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-wz="retry-all">全部重試</button>' : ''}
                        <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="restart">重新開始</button>
                        <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-wz="to-manual">查看工作紀錄（手動模式）</button>
                    </div>`;
                return;
            }
        },

        log(msg) {
            const el = this.panel.querySelector('[data-wz-log]');
            if (el) {
                el.hidden = false;
                el.innerHTML += `<div>${escapeHtml(msg)}</div>`;
            }
        },

        progress(pct, text) {
            const wrap = this.panel.querySelector('[data-wz-progress]');
            const bar = this.panel.querySelector('[data-wz-bar]');
            const label = this.panel.querySelector('[data-wz-progress-text]');
            if (wrap) { wrap.hidden = false; }
            if (bar) { bar.style.width = `${Math.max(0, Math.min(100, pct))}%`; }
            if (label) { label.textContent = text; }
        },

        async runJobToEnd(jobId, phaseLabel) {
            for (let i = 0; i < 2000; i++) {
                await api(`${apiPath}/jobs/${jobId}/run-next`, { method: 'POST' });
                const job = await getJob(jobId);
                const pct = progressOf(job);
                this.progress(pct, `${phaseLabel}：已處理 ${Number(job.processed_count || 0)} 筆（成功 ${Number(job.success_count || 0)}、錯誤 ${Number(job.error_count || 0)}）`);
                if (isTerminal(job.status)) {
                    return job;
                }
                await pause(120);
            }
            throw new Error('執行逾時');
        },

        /* ── v0.7.0 訂單狀態選擇（預設全選 + 未對應詢問） ── */
        async ordersStatusPrompt(packageRef) {
            if (this.ordersStatus && this.autopilot) {
                this.log('全部重試：沿用上次的訂單狀態選擇。');
                return this.ordersStatus;
            }
            let data;
            try {
                data = await api(`${apiPath}/packages/order-statuses`, { method: 'POST', data: { package_ref: packageRef } });
            } catch (error) {
                this.log(`狀態掃描失敗（${error.message || error}），將匯入全部狀態。`);
                return { include: [], map: {} };
            }
            const statuses = Array.isArray(data.statuses) ? data.statuses : [];
            if (!statuses.length) {
                return { include: [], map: {} };
            }
            return await new Promise((resolve) => {
                this._statusResolve = (selection) => { this._statusResolve = null; resolve(selection); };
                this.renderStatusUI(statuses, Array.isArray(data.ys_statuses) ? data.ys_statuses : []);
            });
        },

        renderStatusUI(statuses, ysStatuses) {
            const wrap = this.panel.querySelector('[data-wz-status-wrap]');
            if (!wrap) { return; }
            const options = ysStatuses.map((s) => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
            const rows = statuses.map((row) => {
                const status = String(row.status || '');
                const mapped = row.mapped_to ? String(row.mapped_to) : '';
                const mapCell = mapped
                    ? `<span class="ys-cwci-status-pick__map">→ ${escapeHtml(mapped)}</span>`
                    : `<span class="ys-cwci-status-pick__map is-unmapped">⚠ 未對應，請選擇：</span>
                       <select data-wz-map="${escapeHtml(status)}">${options}</select>`;
                return `
                    <li class="ys-cwci-status-pick__row ${mapped ? '' : 'is-unmapped-row'}">
                        <label>
                            <input type="checkbox" data-wz-st value="${escapeHtml(status)}" checked>
                            <strong>${escapeHtml(status)}</strong>
                            <span class="ys-cwci-status-pick__count">${Number(row.count || 0)} 筆</span>
                        </label>
                        ${mapCell}
                    </li>`;
            }).join('');
            wrap.innerHTML = `
                <div class="ys-cwci-status-pick">
                    <strong>選擇要匯入的訂單狀態（預設全選）</strong>
                    <ul>${rows}</ul>
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-wz="confirm-status">確認並開始匯入</button>
                </div>`;
            this.progress(0, '等待確認訂單狀態選擇…');
        },

        collectStatusUI() {
            const boxes = Array.from(this.panel.querySelectorAll('[data-wz-st]'));
            const checked = boxes.filter((box) => box.checked).map((box) => String(box.value));
            const include = (checked.length === boxes.length) ? [] : checked; // 全選＝不過濾
            const map = {};
            this.panel.querySelectorAll('[data-wz-map]').forEach((select) => {
                map[String(select.getAttribute('data-wz-map'))] = String(select.value);
            });
            const wrap = this.panel.querySelector('[data-wz-status-wrap]');
            if (wrap) { wrap.innerHTML = ''; }
            return { include, map };
        },

        /* ── v0.7.0 匯入工作（direct 的 import 階段 / import 流程共用） ── */
        async createAndRunImport(entity, packageRef, fingerprint, mode, statusSel) {
            if (!packageRef) {
                throw new Error('找不到套件（可能已過期刪除），請重新匯出或重新上傳。');
            }
            const options = { package_ref: packageRef, source_fingerprint: fingerprint, wizard: this.flow, mode };
            if (entity === 'orders' && statusSel) {
                if (Array.isArray(statusSel.include) && statusSel.include.length) { options.status_include = statusSel.include; }
                if (statusSel.map && Object.keys(statusSel.map).length) { options.status_map = statusSel.map; }
            }
            const importJob = await api(`${apiPath}/import-jobs`, { method: 'POST', data: { entity, options } });
            if (importJob?.warning) { this.log(String(importJob.warning)); }
            const done = await this.runJobToEnd(Number(importJob.id), `匯入${entityLabels[entity]}`);
            if (String(done.status) !== 'completed') {
                throw new Error(`匯入未完成（${statusLabels[done.status] || done.status}）`);
            }
            const cursor = safeParse(done.cursor_json) || {};
            this.results[entity] = {
                success: Number(done.success_count || 0),
                errors: Number(done.error_count || 0),
                skippedCount: Number(cursor.skipped || 0)
            };
            this.log(`匯入完成：成功 ${Number(done.success_count || 0)} 筆、錯誤 ${Number(done.error_count || 0)} 筆${Number(cursor.skipped || 0) > 0 ? `、狀態略過 ${Number(cursor.skipped)} 筆` : ''}`);
        },

        async directImportPhase(step, packageRef, mode) {
            let statusSel = null;
            if (step.entity === 'orders') {
                statusSel = await this.ordersStatusPrompt(packageRef);
                this.ordersStatus = statusSel;
            }
            this.progress(0, '建立匯入工作…');
            await this.createAndRunImport(step.entity, packageRef, String(window.ysCwciAdmin.siteFingerprint || ''), mode, statusSel);
        },

        async runEntityStep(step, button) {
            if (this.running) { return; }
            this.running = true;
            setBusy(button, true);
            this.renderActions(step);
            const entity = step.entity;
            const mode = this.panelMode();
            try {
                if (step.kind === 'export' || step.kind === 'direct') {
                    this.progress(0, '建立匯出工作…');
                    const exportJob = await api(`${apiPath}/export-jobs`, { method: 'POST', data: { entity, options: { wizard: this.flow } } });
                    const doneExport = await this.runJobToEnd(Number(exportJob.id), `匯出${entityLabels[entity]}`);
                    if (String(doneExport.status) !== 'completed') {
                        throw new Error(`匯出未完成（${statusLabels[doneExport.status] || doneExport.status}）`);
                    }
                    this.log(`匯出完成：成功 ${Number(doneExport.success_count || 0)} 筆`);
                    if (step.kind === 'export') {
                        const downloadUrl = `${restUrl}/jobs/${Number(doneExport.id)}/download?_wpnonce=${encodeURIComponent(window.ysCwciAdmin.nonce)}`;
                        this.results[entity] = { success: Number(doneExport.success_count || 0), errors: Number(doneExport.error_count || 0), downloadUrl };
                        this.log('套件已就緒，可於完成頁下載。');
                    } else {
                        await this.directImportPhase(step, String(doneExport.package_ref || ''), mode);
                    }
                } else if (step.kind === 'import') {
                    const fileInput = this.panel.querySelector('[data-wz-file]');
                    if (!fileInput || !fileInput.files || !fileInput.files.length) {
                        throw new Error('請先選擇套件 ZIP 檔。');
                    }
                    this.progress(0, '上傳套件…');
                    const formData = new FormData();
                    formData.append('package', fileInput.files[0]);
                    formData.append('entity', entity);
                    const uploadResponse = await fetch(`${restUrl}/packages/upload`, {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'X-WP-Nonce': window.ysCwciAdmin.nonce }, body: formData
                    });
                    const packageInfo = await uploadResponse.json();
                    if (packageInfo.code) { throw new Error(packageInfo.message || '上傳失敗。'); }
                    this.log(`套件已上傳（來源：${packageInfo.manifest?.source?.site_url || '來源站'}）`);
                    const packageRef = String(packageInfo.package_ref || '');
                    let statusSel = null;
                    if (entity === 'orders') {
                        statusSel = await this.ordersStatusPrompt(packageRef);
                        this.ordersStatus = statusSel;
                    }
                    await this.createAndRunImport(entity, packageRef, packageInfo.manifest.source.site_url_hash, mode, statusSel);
                }
                this.running = false;
                this.saveState();
                await loadJobs();
                this.next();
            } catch (error) {
                this.running = false;
                setBusy(button, false);
                this.log(`發生錯誤：${error.message || error}`);
                this.progress(0, '已停止，可修正後重試或略過此步。');
                this.renderActions(step);
            }
        },

        /* ── v0.7.0 中斷繼續 ── */
        async resume() {
            const pending = this.pendingResume || {};
            const saved = pending.saved;
            const unfinished = Array.isArray(pending.unfinished) ? pending.unfinished : [];
            this.pendingResume = null;
            if (saved) {
                this.results = saved.results || {};
                this.retryMode = saved.retryMode === 'overwrite' ? 'overwrite' : 'skip';
                this.ordersStatus = saved.ordersStatus || null;
                this.index = Math.min(Number(saved.index || 0), this.steps.length - 1);
            }
            this.render();
            for (const job of unfinished) {
                const entity = String(job.entity || '');
                const stepIdx = this.steps.findIndex((s) => s.entity === entity);
                if (stepIdx >= 0) { this.index = stepIdx; this.render(); }
                const step = this.steps[this.index];
                this.running = true;
                this.renderActions(step);
                try {
                    const done = await this.runJobToEnd(Number(job.id), `繼續${typeLabels[job.type] || ''}${entityLabels[entity] || entity}`);
                    if (String(done.status) !== 'completed') {
                        throw new Error(`#${Number(job.id)} ${statusLabels[done.status] || done.status}`);
                    }
                    if (job.type === 'export' && this.flow === 'direct') {
                        this.log(`匯出已接續完成：成功 ${Number(done.success_count || 0)} 筆，接著匯入…`);
                        this.running = false; // 狀態選擇需要互動
                        const mode = (job.opts && job.opts.mode === 'overwrite') ? 'overwrite' : this.retryMode;
                        await this.directImportPhase(step, String(done.package_ref || ''), mode);
                    } else if (job.type === 'export') {
                        const downloadUrl = `${restUrl}/jobs/${Number(done.id)}/download?_wpnonce=${encodeURIComponent(window.ysCwciAdmin.nonce)}`;
                        this.results[entity] = { success: Number(done.success_count || 0), errors: Number(done.error_count || 0), downloadUrl };
                    } else {
                        const cursor = safeParse(done.cursor_json) || {};
                        this.results[entity] = { success: Number(done.success_count || 0), errors: Number(done.error_count || 0), skippedCount: Number(cursor.skipped || 0) };
                    }
                    this.running = false;
                    this.saveState();
                    this.next();
                } catch (error) {
                    this.running = false;
                    this.log(`繼續失敗：${error.message || error}`);
                    this.renderActions(step);
                    break;
                }
            }
            await loadJobs();
        },

        async discard() {
            const pending = this.pendingResume || {};
            const unfinished = Array.isArray(pending.unfinished) ? pending.unfinished : [];
            for (const job of unfinished) {
                try { await api(`${apiPath}/jobs/${Number(job.id)}/cancel`, { method: 'POST' }); } catch (e) { /* 不阻擋 */ }
            }
            this.pendingResume = null;
            this.clearState();
            this.results = {};
            this.ordersStatus = null;
            this.index = 0;
            this.render();
            await loadJobs();
        },

        /* ── v0.7.0 全部重試（autopilot 逐步自動執行） ── */
        retryAll() {
            const checked = this.panel.querySelector('[data-wz-retry-mode]:checked');
            this.retryMode = checked && checked.value === 'overwrite' ? 'overwrite' : 'skip';
            this.results = {};
            this.autopilot = true;
            const firstEntity = this.steps.findIndex((s) => !!s.entity);
            this.index = firstEntity >= 0 ? firstEntity : 0;
            this.render();
            this.maybeAutopilot();
        },

        maybeAutopilot() {
            if (!this.autopilot || this.running) { return; }
            const step = this.steps[this.index];
            if (!step || !step.entity) {
                if (step && step.kind === 'done') { this.autopilot = false; }
                return;
            }
            if (step.kind === 'import') { this.autopilot = false; return; } // 上傳需人工選檔
            const btn = this.panel.querySelector('[data-wz="run-entity"]');
            if (btn) {
                window.setTimeout(() => { this.runEntityStep(step, btn); }, 250);
            }
        },

        next() {
            if (this.index < this.steps.length - 1) {
                this.index++;
                this.render();
                if (this.steps[this.index].kind === 'done') {
                    this.autopilot = false;
                    this.clearState(); // 完成＝進度清除（重新整理回到乾淨精靈）
                } else {
                    this.saveState();
                }
                this.maybeAutopilot();
            }
        },
        prev() { if (this.index > 0 && !this.running) { this.index--; this.render(); } },
        skip() {
            const step = this.steps[this.index];
            if (step.entity) { this.results[step.entity] = { skipped: true }; }
            this.next();
        }
    } : null;

    if (wizardRoot && wizard) {
        wizardRoot.addEventListener('click', async (event) => {
            if (event.target.closest('[data-wz-backup-download]')) {
                // 下載由外層的點擊處理接手（downloadBackup），下載成功才解開「已存好備份，下一步」。
                return;
            }
            const btn = event.target.closest('[data-wz]');
            if (!btn) { return; }
            const action = btn.getAttribute('data-wz');
            const step = wizard.steps[wizard.index];
            if (action === 'next') { wizard.next(); }
            if (action === 'prev') { wizard.prev(); }
            if (action === 'skip') { wizard.skip(); }
            if (action === 'restart') { wizard.clearState(); wizard.results = {}; wizard.ordersStatus = null; wizard.autopilot = false; wizard.index = 0; wizard.render(); }
            if (action === 'to-manual') { applyMode('manual'); }
            if (action === 'resume') { wizard.resume(); }
            if (action === 'discard') { wizard.discard(); }
            if (action === 'retry-all') { wizard.retryAll(); }
            if (action === 'confirm-status') {
                const selection = wizard.collectStatusUI();
                wizard.ordersStatus = selection;
                wizard.saveState();
                if (wizard._statusResolve) { wizard._statusResolve(selection); }
            }
            if (action === 'backup' && backupDownloadedThisPage) {
                // 0.8.0：備份已由瀏覽器直接下載（主機不留檔），這裡只前進到下一步。下載成功過才前進。
                wizard.next();
            }
            if (action === 'run-entity') {
                wizard.runEntityStep(step, btn);
            }
        });
    }

    let storedMode = 'wizard';
    try { storedMode = window.localStorage.getItem(MODE_KEY) || 'wizard'; } catch (e) { /* 預設精靈 */ }
    applyMode(storedMode);

    Promise.all([loadCapabilities(), loadJobs(), loadStorage()]).then(() => {
        // 精靈需要 capabilities 決定流程 — 再抓一次（renderCapabilities 沒回傳資料）
        return api(`${apiPath}/capabilities`);
    }).then((caps) => {
        if (wizard) { return wizard.bootWithResume(caps); }
        return undefined;
    }).catch(() => {
        if (wizard && wizard.panel) {
            wizard.panel.innerHTML = '<div class="ys-cwci-alert is-error">無法讀取環境狀態，請改用手動模式。</div>';
        }
    });

    window.setInterval(() => {
        if (!document.hidden && !autoRunningJobId) {
            loadJobs();
        }
    }, 15000);
})();
