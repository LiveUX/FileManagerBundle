/**
 * Lazy-loaded Upload Execution Engine for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/upload_engine_module.js')` when a file upload
 * starts, keeping initial browser_controller.js payload lean for browse/pick-only sessions.
 */

export const DEFAULT_UPLOAD_DENY = Object.freeze([
    'application/x-httpd-php', 'application/x-httpd-php-source', 'application/x-php', 'text/x-php',
    'application/x-sh', 'text/x-shellscript', 'application/x-bash', 'text/x-script.python',
    'text/x-python', 'text/x-perl', 'text/x-ruby', 'text/x-jsp', 'application/x-msdownload',
    'application/x-dosexec', 'application/x-msdos-program', 'application/x-executable',
    'application/x-pie-executable', 'application/x-sharedlib', 'application/x-mach-binary',
    'application/wasm', 'application/java-archive', 'text/html', 'application/xhtml+xml',
    'application/vnd.pwg-xhtml-print+xml', 'application/x-mimearchive', 'text/vnd.wap.wml',
    'text/xml', 'application/xml', 'text/javascript', 'application/javascript',
    'application/x-javascript', 'text/ecmascript', 'application/ecmascript', 'image/svg',
    'text/xsl', 'application/xslt+xml', 'application/vnd.wap.xhtml+xml', 'multipart/related',
    'application/rdf+xml', 'application/x-shockwave-flash', 'application/hta', 'text/vbscript',
    'image/svg+xml-compressed', 'application/x-csh', 'application/x-perl', 'application/x-ruby',
    'application/x-tcl', 'application/vnd.microsoft.portable-executable', 'text/x-msdos-batch',
    'text/x-tcl', 'text/x-awk', 'application/x-java-applet', 'application/x-ms-shortcut',
    'application/x-elf', 'application/x-msi',
]);

function markPostUploadScope(ctrl, volume, targetDir, profile = undefined) {
    ctrl.needsPostUploadRefresh = true;
    if (!ctrl._postUploadScopes) {
        ctrl._postUploadScopes = new Map();
    }
    const prof = typeof profile === 'string' ? profile : String(ctrl.profileValue || '');
    const vol = typeof volume === 'string' ? volume : String(ctrl.volumeValue || '');
    const scopeKey = `${prof}\0${vol}`;
    const dir = String(targetDir || '');
    let dirs = ctrl._postUploadScopes.get(scopeKey);
    if (!dirs) {
        dirs = new Set();
        ctrl._postUploadScopes.set(scopeKey, dirs);
    }
    dirs.add(dir);
}

function abortPresignedMultipartUpload(ctrl, completionToken, volume = '', keepalive = false, explicitAbortUrl = '', profile = undefined) {
    const presignAbortUrl = explicitAbortUrl || (ctrl._getApiUrl?.('presignAbortUrlValue') ?? ctrl.presignAbortUrlValue);
    if (!completionToken || !presignAbortUrl || typeof fetch !== 'function' || (typeof ctrl.isSafeHttpOrPathUrl === 'function' && !ctrl.isSafeHttpOrPathUrl(presignAbortUrl))) {
        return;
    }
    const fetchOpts = {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...ctrl.csrfHeaders() },
        body: JSON.stringify({
            profile: typeof profile === 'string' ? profile : (ctrl.profileValue || ''),
            volume: typeof volume === 'string' ? volume : (ctrl.volumeValue || ''),
            completionToken,
        }),
    };
    if (keepalive) {
        fetchOpts.keepalive = true;
    }
    fetch(presignAbortUrl, fetchOpts).catch(() => {});
}

function uploadPartViaPresignedPut(uploadUrl, blob, headers, onProgress, onRegisterAbort) {
    return new Promise((resolve, reject) => {
        if (typeof XMLHttpRequest === 'undefined') {
            reject(new Error('XMLHttpRequest is unavailable'));
            return;
        }
        const xhr = new XMLHttpRequest();
        if (typeof onRegisterAbort === 'function') {
            onRegisterAbort(() => xhr.abort());
        }

        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable && typeof onProgress === 'function') {
                onProgress(event.loaded, event.total);
            }
        };
        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                const etag = xhr.getResponseHeader('ETag') || xhr.getResponseHeader('etag') || '';
                resolve({ ok: true, status: xhr.status, etag });
            } else {
                reject(new Error(`HTTP ${xhr.status}`));
            }
        };
        xhr.onerror = () => reject(new Error('network_or_cors'));
        xhr.onabort = () => resolve({ ok: false, aborted: true, etag: '' });

        xhr.open('PUT', uploadUrl, true);
        if (headers && typeof headers === 'object') {
            Object.entries(headers).forEach(([k, v]) => {
                if (typeof v === 'string' && v !== '' && k.toLowerCase() !== 'host' && k.toLowerCase() !== 'content-length') {
                    xhr.setRequestHeader(k, v);
                }
            });
        }
        xhr.send(blob);
    });
}

async function processDirectMultipartJob(ctrl, job, presignData, runToken) {
    const jobVolume = typeof job.volume === 'string' ? job.volume : (ctrl.volumeValue || '');
    const jobProfile = typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || '');
    const parts = Array.isArray(presignData.parts) ? presignData.parts : [];
    const partSize = Number(presignData.partSize || 10485760);
    const totalBytes = Math.max(1, job.file.size);
    const parsedRetries = Number(ctrl.maxRetriesValue);
    const maxRetries = Number.isFinite(parsedRetries) ? Math.max(0, parsedRetries) : 3;
    const concurrency = Math.max(1, Math.min(4, Number(ctrl.parallelUploadsValue) || 3));

    if (!job.directMultipart) {
        job.directMultipart = {
            completionToken: presignData.completionToken,
            parts,
            partSize,
            completedParts: new Map(),
            inFlightBytes: new Map(),
        };
    }
    const state = job.directMultipart;
    job.totalChunks = parts.length;
    job.chunkIndex = state.completedParts.size;

    const activeAborts = new Set();
    job.abortController = {
        abort: () => {
            activeAborts.forEach((fn) => {
                try { fn(); } catch (_) { }
            });
        },
    };

    let completedBytes = 0;
    for (const p of state.parts) {
        if (state.completedParts.has(Number(p.partNumber))) {
            const pSize = Number(p.size);
            if (Number.isFinite(pSize) && pSize > 0) {
                completedBytes += pSize;
            }
        }
    }

    let lastPaint = 0;
    const updateProgress = (force = false) => {
        const now = Date.now();
        if (!force && now - lastPaint < 120) {
            return;
        }
        let loaded = completedBytes;
        for (const inFlight of state.inFlightBytes.values()) {
            loaded += inFlight;
        }
        const pct = Math.min(99, Math.round((loaded / totalBytes) * 100));
        job.chunkIndex = state.completedParts.size;
        if (force || pct !== job.directProgress) {
            lastPaint = now;
            job.directProgress = pct;
            ctrl.renderUploadQueue();
        }
    };

    const pending = state.parts.filter((p) => !state.completedParts.has(Number(p.partNumber)));
    let cursor = 0;
    let fatalError = null;
    let fatalFallbackEligible = false;
    const failFatal = (msg, fallbackEligible = false) => {
        if (!fatalError) {
            fatalError = msg;
            fatalFallbackEligible = fallbackEligible;
        } else if (fallbackEligible) {
            fatalFallbackEligible = true;
        }
        for (const fn of Array.from(activeAborts)) {
            try { fn(); } catch (_) { }
        }
        activeAborts.clear();
    };

    const worker = async () => {
        while (cursor < pending.length) {
            if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken || fatalError) {
                return;
            }
            const part = pending[cursor];
            cursor += 1;
            if (!(typeof ctrl.isSafePresignedUploadUrl === 'function' ? ctrl.isSafePresignedUploadUrl(part.uploadUrl) : isSafePresignedUploadUrl(part.uploadUrl))) {
                failFatal(ctrl.t('errors.upload_failed'));
                return;
            }
            const partNum = Number(part.partNumber);
            const partSize = Number(part.size);
            const start = (partNum - 1) * state.partSize;
            if (!Number.isInteger(partNum) || partNum < 1 || !Number.isFinite(state.partSize) || state.partSize <= 0 || !Number.isFinite(partSize) || partSize <= 0 || !Number.isFinite(start) || start < 0 || start >= job.file.size) {
                failFatal(ctrl.t('errors.upload_failed'));
                return;
            }
            const end = Math.min(job.file.size, start + partSize);
            const blob = job.file.slice(start, end);

            let attempt = 0;
            let partDone = false;
            while (!partDone && attempt <= maxRetries) {
                if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken || fatalError) {
                    return;
                }
                let abortFn = null;
                try {
                    const res = await uploadPartViaPresignedPut(
                        part.uploadUrl,
                        blob,
                        part.headers || {},
                        (loaded) => {
                            if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken || fatalError) {
                                return;
                            }
                            state.inFlightBytes.set(partNum, Math.min(partSize, loaded));
                            updateProgress(false);
                        },
                        (fn) => {
                            abortFn = fn;
                            activeAborts.add(fn);
                        },
                    );
                    if (abortFn) {
                        activeAborts.delete(abortFn);
                    }
                    if (res.aborted || ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken || fatalError) {
                        state.inFlightBytes.delete(partNum);
                        return;
                    }
                    if (!res.etag) {
                        failFatal(ctrl.t('errors.cloud_cors_failed'), true);
                        return;
                    }
                    state.inFlightBytes.delete(partNum);
                    if (!state.completedParts.has(partNum)) {
                        completedBytes += partSize;
                    }
                    state.completedParts.set(partNum, res.etag);
                    partDone = true;
                    updateProgress(true);
                } catch (err) {
                    if (abortFn) {
                        activeAborts.delete(abortFn);
                    }
                    state.inFlightBytes.delete(partNum);
                    if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken || fatalError) {
                        return;
                    }
                    attempt += 1;
                    if (attempt > maxRetries) {
                        const isCorsOrNet = err?.message === 'network_or_cors';
                        failFatal(
                            isCorsOrNet
                                ? ctrl.t('errors.cloud_cors_failed')
                                : `${ctrl.t('errors.upload_failed')} (${err?.message || 'part'})`,
                            isCorsOrNet,
                        );
                        return;
                    }
                    await new Promise((resolve) => {
                        let done = false;
                        const finish = () => {
                            if (done) {
                                return;
                            }
                            done = true;
                            clearTimeout(timer);
                            activeAborts.delete(finish);
                            resolve();
                        };
                        const timer = setTimeout(finish, Math.min(4000, 600 * attempt));
                        activeAborts.add(finish);
                    });
                }
            }
        }
    };

    const workers = [];
    for (let i = 0; i < Math.min(concurrency, pending.length); i += 1) {
        workers.push(worker());
    }
    await Promise.all(workers);
    job.abortController = null;

    if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
        return true;
    }
    if (fatalError) {
        if (state.completionToken) {
            abortPresignedMultipartUpload(ctrl, state.completionToken, jobVolume, false, '', jobProfile);
        }
        job.directMultipart = null;
        const fallbackEnabled = (ctrl.getDirectUpload?.() ?? ctrl.directUploadValue)?.fallbackToServer !== false;
        const serverMaxBytes = typeof ctrl.getEffectiveMaxUploadForVolume === 'function'
            ? (ctrl.getEffectiveMaxUploadForVolume(jobVolume, false)?.bytes ?? 0)
            : 0;
        if (fallbackEnabled && fatalFallbackEligible && (serverMaxBytes <= 0 || job.file.size <= serverMaxBytes)) {
            job.directUpload = false;
            job.directProgress = null;
            return false;
        }
        job.status = 'error';
        job.error = fatalError;
        ctrl.showStatus(`${job.file.name} — ${fatalError}`, 'danger');
        ctrl.renderUploadQueue();
        return true;
    }

    job.directProgress = 99;
    ctrl.renderUploadQueue();

    const completedList = Array.from(state.completedParts.entries())
        .sort((a, b) => a[0] - b[0])
        .map(([partNumber, etag]) => ({ partNumber, etag }));

    const completeAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
    job.abortController = completeAbort;
    job.completing = true;
    ctrl.renderUploadQueue();
    try {
        const completeRes = await fetch(ctrl._getApiUrl?.('presignCompleteUrlValue') ?? ctrl.presignCompleteUrlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...ctrl.csrfHeaders() },
            body: JSON.stringify({
                profile: jobProfile,
                volume: jobVolume,
                completionToken: state.completionToken,
                parts: completedList,
            }),
            signal: completeAbort ? completeAbort.signal : undefined,
        });
        let jsonValid = true;
        const rawComplete = await completeRes.json().catch(() => {
            jsonValid = false;
            return null;
        });
        const isCompObj = Boolean(rawComplete && typeof rawComplete === 'object' && !Array.isArray(rawComplete));
        const completeData = isCompObj ? rawComplete : {};
        if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
            return true;
        }
        if (completeRes.ok && jsonValid && isCompObj && completeData.ok === true) {
            ctrl.uploadJobs = ctrl.uploadJobs.filter((j) => j.id !== job.id);
            markPostUploadScope(ctrl, jobVolume, job.targetDir, jobProfile);
            ctrl.renderUploadQueue();
            return true;
        }
        if (completeRes.status < 500 && !(completeRes.ok && (!jsonValid || !isCompObj))) {
            if (state.completionToken) {
                abortPresignedMultipartUpload(ctrl, state.completionToken, jobVolume, false, '', jobProfile);
            }
            job.directMultipart = null;
        }
        job.status = 'error';
        job.error = completeData?.error || `${ctrl.t('errors.upload_failed')} (HTTP ${completeRes.status})`;
        ctrl.renderUploadQueue();
        return true;
    } catch (_) {
        if (ctrl.isDisconnected || job.cancelled || completeAbort?.signal?.aborted || job.runToken !== runToken) {
            return true;
        }
        job.status = 'error';
        job.error = ctrl.t('errors.upload_network');
        ctrl.renderUploadQueue();
        return true;
    } finally {
        job.completing = false;
        if (job.abortController === completeAbort) {
            job.abortController = null;
        }
    }
}

async function completeDirectSingleUpload(ctrl, job, completionToken, jobVolume, runToken) {
    const jobProfile = typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || '');
    job.directProgress = 99;
    job.completing = true;
    ctrl.renderUploadQueue();

    const completeAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
    job.abortController = completeAbort;
    try {
        const completeRes = await fetch(ctrl._getApiUrl?.('presignCompleteUrlValue') ?? ctrl.presignCompleteUrlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...ctrl.csrfHeaders() },
            body: JSON.stringify({
                profile: jobProfile,
                volume: jobVolume,
                completionToken,
            }),
            signal: completeAbort ? completeAbort.signal : undefined,
        });
        let jsonValid = true;
        const rawComplete = await completeRes.json().catch(() => {
            jsonValid = false;
            return null;
        });
        const isCompObj = Boolean(rawComplete && typeof rawComplete === 'object' && !Array.isArray(rawComplete));
        const completeData = isCompObj ? rawComplete : {};
        if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
            return true;
        }
        if (completeRes.ok && jsonValid && isCompObj && completeData.ok === true) {
            job.directSingle = null;
            ctrl.uploadJobs = ctrl.uploadJobs.filter((j) => j.id !== job.id);
            markPostUploadScope(ctrl, jobVolume, job.targetDir, jobProfile);
            ctrl.renderUploadQueue();
            return true;
        }
        if (completeRes.status < 500 && !(completeRes.ok && (!jsonValid || !isCompObj)) && completionToken) {
            abortPresignedMultipartUpload(ctrl, completionToken, jobVolume, false, '', jobProfile);
            job.directSingle = null;
        }
        job.status = 'error';
        job.error = completeData?.error || `${ctrl.t('errors.upload_failed')} (HTTP ${completeRes.status})`;
        ctrl.renderUploadQueue();
        return true;
    } catch (_) {
        if (ctrl.isDisconnected || job.cancelled || completeAbort?.signal?.aborted || job.runToken !== runToken) {
            return true;
        }
        job.status = 'error';
        job.error = ctrl.t('errors.upload_network');
        ctrl.renderUploadQueue();
        return true;
    } finally {
        job.completing = false;
        if (job.abortController === completeAbort) {
            job.abortController = null;
        }
    }
}

async function processDirectUploadJob(ctrl, job, runToken) {
    const jobVolume = typeof job.volume === 'string' ? job.volume : (ctrl.volumeValue || '');
    const jobProfile = typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || '');
    const fallbackEnabled = (ctrl.getDirectUpload?.() ?? ctrl.directUploadValue)?.fallbackToServer !== false;

    if (job.directMultipart) {
        return processDirectMultipartJob(ctrl, job, job.directMultipart, runToken);
    }
    if (job.directSingle?.completedPut && job.directSingle.completionToken) {
        job.directUpload = true;
        return completeDirectSingleUpload(ctrl, job, job.directSingle.completionToken, jobVolume, runToken);
    }

    const abortController = typeof AbortController !== 'undefined' ? new AbortController() : null;
    job.abortController = abortController;
    job.directUpload = true;
    job.directProgress = 0;
    ctrl.renderUploadQueue();

    const presignAbortUrl = ctrl._getApiUrl?.('presignAbortUrlValue') ?? ctrl.presignAbortUrlValue;
    let presignData = null;
    try {
        const initRes = await fetch(ctrl._getApiUrl?.('presignUrlValue') ?? ctrl.presignUrlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...ctrl.csrfHeaders() },
            body: JSON.stringify({
                profile: jobProfile,
                volume: jobVolume,
                path: job.targetDir || '',
                filename: job.file.name,
                size: job.file.size,
                mime: job.file.type || '',
            }),
            signal: abortController ? abortController.signal : undefined,
        });
        presignData = await initRes.json().catch(() => ({}));
        if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
            if (presignData?.completionToken) {
                abortPresignedMultipartUpload(ctrl, presignData.completionToken, jobVolume, ctrl.isDisconnected, presignAbortUrl, jobProfile);
            }
            return true;
        }
        const serverMaxBytes = typeof ctrl.getEffectiveMaxUploadForVolume === 'function'
            ? (ctrl.getEffectiveMaxUploadForVolume(jobVolume, false)?.bytes ?? 0)
            : 0;
        const withinServerLimit = serverMaxBytes <= 0 || job.file.size <= serverMaxBytes;
        if (!initRes.ok || !presignData?.ok) {
            if (fallbackEnabled && withinServerLimit && (presignData?.code === 'errors.direct_upload_unsupported' || initRes.status >= 500 || initRes.status === 404)) {
                job.directUpload = false;
                job.directProgress = null;
                return false;
            }
            job.status = 'error';
            job.error = presignData?.error || `${ctrl.t('errors.upload_failed')} (HTTP ${initRes.status})`;
            ctrl.renderUploadQueue();
            return true;
        }
    } catch (_) {
        if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
            return true;
        }
        const serverMaxBytes = typeof ctrl.getEffectiveMaxUploadForVolume === 'function'
            ? (ctrl.getEffectiveMaxUploadForVolume(jobVolume, false)?.bytes ?? 0)
            : 0;
        if (fallbackEnabled && (serverMaxBytes <= 0 || job.file.size <= serverMaxBytes)) {
            job.directUpload = false;
            job.directProgress = null;
            return false;
        }
        job.status = 'error';
        job.error = ctrl.t('errors.upload_network');
        ctrl.renderUploadQueue();
        return true;
    } finally {
        if (job.abortController === abortController) {
            job.abortController = null;
        }
    }

    if (presignData.mode === 'multipart' && Array.isArray(presignData.parts) && presignData.parts.length > 0) {
        if (!presignData.completionToken) {
            job.status = 'error';
            job.error = ctrl.t('errors.upload_failed');
            ctrl.renderUploadQueue();
            return true;
        }
        return processDirectMultipartJob(ctrl, job, presignData, runToken);
    }

    if (!(typeof ctrl.isSafePresignedUploadUrl === 'function' ? ctrl.isSafePresignedUploadUrl(presignData.uploadUrl) : isSafePresignedUploadUrl(presignData.uploadUrl))) {
        if (presignData.completionToken) {
            abortPresignedMultipartUpload(ctrl, presignData.completionToken, jobVolume, ctrl.isDisconnected, presignAbortUrl, jobProfile);
        }
        job.status = 'error';
        job.error = ctrl.t('errors.upload_failed');
        ctrl.renderUploadQueue();
        return true;
    }

    if (!presignData.completionToken) {
        job.status = 'error';
        job.error = ctrl.t('errors.upload_failed');
        ctrl.renderUploadQueue();
        return true;
    }

    job.directSingle = { completionToken: presignData.completionToken, completedPut: false };
    job.totalChunks = 1;
    job.chunkIndex = 0;
    ctrl.renderUploadQueue();

    try {
        let lastPaint = 0;
        const putResult = await uploadPartViaPresignedPut(
            presignData.uploadUrl,
            job.file,
            presignData.headers || {},
            (loaded, total) => {
                if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken || total <= 0) {
                    return;
                }
                const pct = Math.min(99, Math.round((loaded / total) * 100));
                const now = Date.now();
                if (pct !== job.directProgress && (now - lastPaint >= 120 || pct >= 99)) {
                    lastPaint = now;
                    job.directProgress = pct;
                    ctrl.renderUploadQueue();
                }
            },
            (abortFn) => {
                job.abortController = { abort: abortFn };
            },
        );
        job.abortController = null;
        if (ctrl.isDisconnected || job.cancelled || putResult.aborted || job.runToken !== runToken) {
            return true;
        }
        if (job.directSingle) {
            job.directSingle.completedPut = true;
        }
    } catch (err) {
        job.abortController = null;
        if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
            return true;
        }
        if (job.directSingle?.completionToken) {
            abortPresignedMultipartUpload(ctrl, job.directSingle.completionToken, jobVolume, ctrl.isDisconnected, presignAbortUrl, jobProfile);
        }
        job.directSingle = null;
        const serverMaxBytes = typeof ctrl.getEffectiveMaxUploadForVolume === 'function'
            ? (ctrl.getEffectiveMaxUploadForVolume(jobVolume, false)?.bytes ?? 0)
            : 0;
        if (fallbackEnabled && err?.message === 'network_or_cors' && (serverMaxBytes <= 0 || job.file.size <= serverMaxBytes)) {
            job.directUpload = false;
            job.directProgress = null;
            return false;
        }
        job.status = 'error';
        job.error = err?.message === 'network_or_cors'
            ? ctrl.t('errors.cloud_cors_failed')
            : ctrl.t('errors.upload_network');
        ctrl.renderUploadQueue();
        return true;
    }

    return completeDirectSingleUpload(ctrl, job, presignData.completionToken, jobVolume, runToken);
}

export function matchesMimePatternList(mime, patterns, filename = '') {
    const normalizedMime = String(mime ?? '').split(';')[0].trim().toLowerCase();
    const dotIdx = String(filename ?? '').lastIndexOf('.');
    const ext = dotIdx > -1 ? String(filename).slice(dotIdx + 1).trim().toLowerCase() : '';
    if (!Array.isArray(patterns) || patterns.length === 0) {
        return false;
    }
    for (const rawPattern of patterns) {
        const pattern = String(rawPattern ?? '').split(';')[0].trim().toLowerCase();
        if (!pattern) {
            continue;
        }
        if (pattern === '*' || pattern === '*/*') {
            return true;
        }
        if (pattern.includes('/')) {
            if (!normalizedMime) {
                continue;
            }
            if (pattern === normalizedMime) {
                return true;
            }
            if (pattern.endsWith('/*') && normalizedMime.startsWith(pattern.slice(0, -1))) {
                return true;
            }
        } else if (ext) {
            const normPatExt = pattern.startsWith('.') ? pattern.slice(1) : pattern;
            if (normPatExt !== '' && normPatExt === ext) {
                return true;
            }
        }
    }
    return false;
}

export async function enqueueFiles(ctrl, files, targetDir, targetVolume = ctrl.volumeValue, options = {}) {
    if (ctrl.isDisconnected) {
        return;
    }
    const list = Array.from(files || []);
    if (list.length === 0) {
        return;
    }
    const jobVolume = typeof targetVolume === 'string' ? targetVolume : (ctrl.volumeValue || '');
    const jobProfile = ctrl.profileValue || '';
    const jobLocale = ctrl.localeValue || '';
    const results = new Array(list.length);
    let cursor = 0;
    const workerCount = Math.min(4, list.length);

    const readUploadList = (fnName, propName, attrSuffix) => {
        const list = typeof ctrl[fnName] === 'function'
            ? ctrl[fnName]()
            : (typeof ctrl._memoJsonValue === 'function'
                ? ctrl._memoJsonValue(propName, attrSuffix, [])
                : ctrl[propName]);
        return Array.isArray(list) ? list : [];
    };
    const rawDeny = readUploadList('getUploadDeny', 'uploadDenyValue', 'upload-deny');
    const denyList = (ctrl.hasUploadDenyValue === true || rawDeny.length > 0) ? rawDeny : DEFAULT_UPLOAD_DENY;
    const allowList = readUploadList('getUploadAllow', 'uploadAllowValue', 'upload-allow');

    const runWorker = async () => {
        while (!ctrl.isDisconnected) {
            const idx = cursor;
            cursor += 1;
            if (idx >= list.length) {
                break;
            }
            const file = list[idx];
            const jobId = `up_${Date.now()}_${idx}_${Math.random().toString(36).slice(2, 8)}`;

            // Instant 0ms client-side pre-flight size validation (saves bandwidth & server load)
            const directEligible = isDirectUploadEligibleForPreflight(ctrl, file, jobVolume);
            const effectiveMax = ctrl.getEffectiveMaxUploadForVolume(jobVolume, directEligible);
            const effectiveMaxSize = effectiveMax.bytes;
            const effectiveMaxLabel = effectiveMax.label;
            if (effectiveMaxSize > 0 && file.size > effectiveMaxSize) {
                const msg = ctrl.t('errors.file_too_large', {
                    name: file.name,
                    actual: ctrl.formatBytes(file.size),
                    max: effectiveMaxLabel,
                });
                results[idx] = {
                    job: {
                        id: jobId, file, profile: jobProfile, locale: jobLocale, volume: jobVolume, targetDir, chunkIndex: 0, totalChunks: 1,
                        status: 'error', retryCount: 0, retrying: false,
                        paused: false, cancelled: false, error: msg, preFlightError: true,
                    },
                    errorMsg: msg,
                };
                continue;
            }

            // Instant 0ms client-side MIME/extension hint check (server still enforces magic bytes)
            if (file.type || file.name) {
                const denied = matchesMimePatternList(file.type, denyList, file.name);
                const notAllowed = allowList.length > 0 && !matchesMimePatternList(file.type, allowList, file.name);
                if (denied || notAllowed) {
                    const msg = ctrl.t('errors.file_type_denied', { name: file.name, type: file.type || String(file.name || '').split('.').pop() || '' });
                    results[idx] = {
                        job: {
                            id: jobId, file, profile: jobProfile, locale: jobLocale, volume: jobVolume, targetDir, chunkIndex: 0, totalChunks: 1,
                            status: 'error', retryCount: 0, retrying: false,
                            paused: false, cancelled: false, error: msg, preFlightError: true,
                        },
                        errorMsg: msg,
                    };
                    continue;
                }
            }

            // Optional client-side image resolution & aspect ratio pre-flight check
            const imgErr = hasActiveImageConstraints(ctrl) ? await ctrl.checkClientImageConstraints(file) : null;
            if (ctrl.isDisconnected) {
                return;
            }
            if (imgErr) {
                results[idx] = {
                    job: {
                        id: jobId, file, profile: jobProfile, locale: jobLocale, volume: jobVolume, targetDir, chunkIndex: 0, totalChunks: 1,
                        status: 'error', retryCount: 0, retrying: false,
                        paused: false, cancelled: false, error: imgErr, preFlightError: true,
                    },
                    errorMsg: imgErr,
                };
                continue;
            }

            const effectiveChunk = Math.max(262144, ctrl.chunkSizeValue || 2097152);
            const totalChunks = ctrl.chunkEnabledValue ? Math.max(1, Math.ceil(file.size / effectiveChunk)) : 1;
            results[idx] = {
                job: {
                    id: jobId,
                    file, profile: jobProfile, locale: jobLocale, volume: jobVolume, targetDir, chunkIndex: 0, totalChunks, chunkSize: effectiveChunk,
                    status: 'queued', retryCount: 0, retrying: false,
                    paused: false, cancelled: false, abortController: null,
                    error: null, preFlightError: false,
                },
                errorMsg: null,
            };
        }
    };

    await Promise.all(Array.from({ length: workerCount }, () => runWorker()));
    if (ctrl.isDisconnected) {
        return;
    }
    for (let i = 0; i < results.length; i += 1) {
        const entry = results[i];
        if (!entry) {
            continue;
        }
        ctrl.uploadJobs.push(entry.job);
        if (entry.errorMsg) {
            ctrl.showStatus(entry.errorMsg, 'danger');
        }
    }
    if (!options?.deferRender) {
        ctrl.pumpUploadQueue();
        ctrl.renderUploadQueue();
    }
}

export async function processUploadJob(ctrl, job) {
    if (ctrl.isDisconnected || job.cancelled || job.paused) {
        ctrl.activeUploads = Math.max(0, (ctrl.activeUploads || 1) - 1);
        if (!ctrl.isDisconnected) {
            ctrl.pumpUploadQueue();
            await ctrl.maybeFlushPostUploadRefresh();
        }
        return;
    }
    const chunkBytes = job.chunkSize || ctrl.chunkSizeValue || 2097152;
    const parsedRetries = Number(ctrl.maxRetriesValue);
    const maxRetries = Number.isFinite(parsedRetries) ? Math.max(0, parsedRetries) : 3;
    const runToken = (job.runToken || 0) + 1;
    job.runToken = runToken;
    job.activeWorkers = (job.activeWorkers || 0) + 1;

    try {
        if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
            return;
        }
        const resolvedJobVolume = typeof job.volume === 'string' ? job.volume : (ctrl.volumeValue || '');
        const resolvedJobProfile = typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || '');
        const resolvedJobLocale = typeof job.locale === 'string' ? job.locale : (ctrl.localeValue || '');
        if (job.directMultipart || job.directSingle?.completedPut || (!job.directUploadFallback && ctrl.shouldUseDirectUpload(job.file, resolvedJobVolume))) {
            const handledDirectly = await processDirectUploadJob(ctrl, job, runToken);
            if (handledDirectly) {
                return;
            }
            // Remember direct-upload fallback on this job so Pause/Resume or Retry does not
            // repeat failing direct-S3 calls or reset already-uploaded server chunks to 0.
            job.directUploadFallback = true;
            job.chunkIndex = 0;
            job.totalChunks = (ctrl.chunkEnabledValue && job.file.size > chunkBytes)
                ? Math.ceil(job.file.size / chunkBytes)
                : 1;
        }
        while (job.chunkIndex < job.totalChunks) {
            if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
                return;
            }
            const start = job.chunkIndex * chunkBytes;
            const end = job.totalChunks === 1 ? job.file.size : Math.min(job.file.size, start + chunkBytes);
            const formData = new FormData();
            formData.append('profile', resolvedJobProfile);
            formData.append('volume', resolvedJobVolume);
            formData.append('locale', resolvedJobLocale);
            formData.append('path', job.targetDir || '');
            formData.append('uploadId', job.id);
            formData.append('chunkIndex', String(job.chunkIndex));
            formData.append('totalChunks', String(job.totalChunks));
            formData.append('filename', job.file.name);
            formData.append('file', job.file.slice(start, end), job.file.name);

            let retryable = false;
            let failureMessage = '';
            const abortController = typeof AbortController !== 'undefined' ? new AbortController() : null;
            job.abortController = abortController;

            try {
                const res = await fetch(ctrl._getApiUrl?.('uploadUrlValue') ?? ctrl.uploadUrlValue, {
                    method: 'POST',
                    headers: ctrl.csrfHeaders(),
                    body: formData,
                    signal: abortController ? abortController.signal : undefined,
                });
                const rawData = await res.json().catch(() => ({}));
                const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
                if (ctrl.isDisconnected || job.cancelled || job.runToken !== runToken) {
                    return;
                }
                const committed = Boolean(res.ok && data.ok);
                if (job.paused && !committed) {
                    return;
                }
                if (committed) {
                    const isFinalChunk = job.chunkIndex === job.totalChunks - 1;
                    if (isFinalChunk && data.completed === false) {
                        job.chunkIndex = 0;
                        failureMessage = data.error || ctrl.t('errors.upload_failed');
                        retryable = true;
                    } else {
                        if (data.warning) {
                            ctrl.showStatus(data.warning, 'warning');
                        }
                        job.chunkIndex += 1;
                        job.retryCount = 0;
                        job.retrying = false;
                        if (data.completed === true || job.chunkIndex >= job.totalChunks) {
                            ctrl.uploadJobs = ctrl.uploadJobs.filter((j) => j.id !== job.id);
                            markPostUploadScope(ctrl, resolvedJobVolume, job.targetDir, resolvedJobProfile);
                            ctrl.renderUploadQueue();
                            return;
                        }
                        ctrl.renderUploadQueue();
                        if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
                            return;
                        }
                        continue;
                    }
                }
                if (!failureMessage) {
                    if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
                        return;
                    }
                    failureMessage = data.error || `${ctrl.t('errors.upload_failed')} (HTTP ${res.status})`;
                    retryable = res.status >= 500 || res.status === 429;
                }
            } catch (_) {
                if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
                    return;
                }
                failureMessage = ctrl.t('errors.upload_network');
                retryable = true;
            } finally {
                if (job.abortController === abortController) {
                    job.abortController = null;
                }
            }

            if (retryable && job.retryCount < maxRetries) {
                job.retryCount += 1;
                job.retrying = true;
                ctrl.renderUploadQueue();
                const delayMs = 600 * Math.pow(2, job.retryCount - 1);
                await new Promise((resolve) => {
                    job.retryResolve = resolve;
                    job.retryTimer = setTimeout(() => {
                        job.retryTimer = null;
                        if (job.retryResolve === resolve) {
                            job.retryResolve = null;
                        }
                        resolve();
                    }, delayMs);
                });
                job.retrying = false;
                if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
                    return;
                }
                continue;
            }

            job.status = 'error';
            job.retrying = false;
            job.error = failureMessage;
            ctrl.showStatus(`${job.file.name} — ${failureMessage}`, 'danger');
            ctrl.renderUploadQueue();
            return;
        }

        if (ctrl.isDisconnected || job.cancelled || job.paused || job.runToken !== runToken) {
            return;
        }
        ctrl.uploadJobs = ctrl.uploadJobs.filter((j) => j.id !== job.id);
        markPostUploadScope(ctrl, resolvedJobVolume, job.targetDir, resolvedJobProfile);
        ctrl.renderUploadQueue();
    } finally {
        if (job.runToken === runToken) {
            job.abortController = null;
        }
        job.activeWorkers = Math.max(0, (job.activeWorkers || 1) - 1);
        ctrl.activeUploads = Math.max(0, ctrl.activeUploads - 1);
        if (!ctrl.isDisconnected) {
            ctrl.pumpUploadQueue();
            await ctrl.maybeFlushPostUploadRefresh();
        }
    }
}

export async function maybeFlushPostUploadRefresh(ctrl) {
    if (ctrl.isDisconnected) {
        return;
    }
    const hasPending = ctrl.uploadJobs.some((j) => j.status === 'queued' || j.status === 'uploading');
    if (ctrl.activeUploads === 0 && !hasPending && ctrl.needsPostUploadRefresh) {
        ctrl.needsPostUploadRefresh = false;
        const scopes = ctrl._postUploadScopes;
        ctrl._postUploadScopes = null;
        const createdDirs = Boolean(ctrl._postUploadCreatedDirs);
        ctrl._postUploadCreatedDirs = false;
        const activeVol = ctrl.volumeValue || '';
        const activeDir = ctrl.pathValue || '';
        const caps = ctrl.getCapabilities();
        const showCounts = caps.showFolderItemCount === true;
        const quotaActive = caps.showQuota !== false
            && Boolean((ctrl._lastQuota ?? ctrl.initialQuotaValue)?.enabled);
        const canScopedInvalidate = Boolean(
            !ctrl.trashMode
            && !ctrl.recursiveSearch
            && !createdDirs
            && !showCounts
            && scopes instanceof Map
            && scopes.size > 0
            && typeof ctrl.invalidateScope === 'function',
        );
        if (canScopedInvalidate) {
            const activeProfile = ctrl.profileValue || '';
            let activeDirAffected = false;
            let activeVolAffected = false;
            let deferredForeignScopes = null;
            for (const [scopeKey, dirs] of scopes.entries()) {
                const sepIdx = scopeKey.indexOf('\0');
                const scopeProf = sepIdx >= 0 ? scopeKey.slice(0, sepIdx) : activeProfile;
                const vol = sepIdx >= 0 ? scopeKey.slice(sepIdx + 1) : scopeKey;
                if (scopeProf !== activeProfile) {
                    if (!deferredForeignScopes) {
                        deferredForeignScopes = new Map();
                    }
                    deferredForeignScopes.set(scopeKey, dirs);
                    continue;
                }
                const dirList = Array.from(dirs);
                ctrl.invalidateScope(vol, dirList, { tree: false });
                if (vol === activeVol) {
                    activeVolAffected = true;
                    if (dirs.has(activeDir)) {
                        activeDirAffected = true;
                    }
                }
            }
            if (deferredForeignScopes) {
                ctrl._postUploadScopes = deferredForeignScopes;
                ctrl.needsPostUploadRefresh = true;
            }
            if (activeDirAffected || (quotaActive && activeVolAffected)) {
                if (!activeDirAffected) {
                    ctrl.dirEtags?.delete?.(ctrl.cacheKey?.(activeVol, activeDir));
                }
                await ctrl.refreshDirectoryAndTree({ includeTree: false });
            }
            return;
        }
        ctrl.invalidateClientCaches();
        if (ctrl.trashMode) {
            await ctrl.refreshFullTree(true);
            return;
        }
        await ctrl.refreshDirectoryAndTree();
    }
}

function hasActiveImageConstraints(ctrl) {
    const c = ctrl.getImageConstraints?.() ?? ctrl.imageConstraintsValue ?? {};
    return Boolean(c.minWidth || c.minHeight || c.maxWidth || c.maxHeight || c.aspectRatio);
}

export function pumpUploadQueue(ctrl) {
    if (ctrl.isDisconnected) {
        return;
    }
    const limit = Math.max(1, Math.min(10, Number(ctrl.parallelUploadsValue) || 3));
    while (ctrl.activeUploads < limit) {
        const nextJob = ctrl.uploadJobs.find((j) => (
            j.status === 'queued'
            && !j.paused
            && !j.cancelled
            && !j.error
            && (j.activeWorkers || 0) === 0
        ));
        if (!nextJob) {
            break;
        }
        nextJob.status = 'uploading';
        ctrl.activeUploads += 1;
        ctrl.processUploadJob(nextJob);
    }
}

function isDirectUploadEligibleForPreflight(ctrl, file, volumeName = ctrl.volumeValue) {
    const cfg = ctrl.getDirectUpload();
    const presignUrl = ctrl._getApiUrl?.('presignUrlValue') ?? ctrl.presignUrlValue;
    const presignCompleteUrl = ctrl._getApiUrl?.('presignCompleteUrlValue') ?? ctrl.presignCompleteUrlValue;
    if (!cfg || cfg.enabled !== true || !presignUrl || !presignCompleteUrl) {
        return false;
    }
    if (!file || typeof file.size !== 'number' || file.size <= 0) {
        return false;
    }
    const ext = String(file.name || '').split('.').pop()?.toLowerCase() || '';
    const mimeLower = String(file.type || '').toLowerCase();
    if (ext === 'svg' || mimeLower.includes('svg')) {
        return false;
    }
    const isRasterImage = mimeLower.startsWith('image/') || /^(jpe?g|png|gif|webp|avif|bmp|ico|tiff?)$/.test(ext);
    if (isRasterImage && (cfg.serverSideImages === true || hasActiveImageConstraints(ctrl))) {
        return false;
    }
    const vol = typeof volumeName === 'string' ? volumeName : (ctrl.volumeValue || '');
    const drivers = cfg.volumeDrivers && typeof cfg.volumeDrivers === 'object' ? cfg.volumeDrivers : {};
    if (!Object.prototype.hasOwnProperty.call(drivers, vol) || drivers[vol] !== 'AwsS3') {
        return false;
    }
    const minSize = Number(cfg.minSize || 0);
    return file.size >= minSize;
}

export function shouldUseDirectUpload(ctrl, file, volumeName = ctrl.volumeValue) {
    if (!isDirectUploadEligibleForPreflight(ctrl, file, volumeName)) {
        return false;
    }
    const cfg = ctrl.getDirectUpload();
    const effective = ctrl.getEffectiveMaxUploadForVolume?.(volumeName, true);
    const maxSize = Number(effective?.bytes || cfg.maxSize || 5368709120);
    return file.size <= maxSize;
}

export function isSafePresignedUploadUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
        return false;
    }
    try {
        const parsed = new URL(rawUrl);
        if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
            return false;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return false;
        }
        return parsed.hostname !== '';
    } catch (_) {
        return false;
    }
}

export function abortUploadJob(job) {
    job.runToken = (job.runToken || 0) + 1;
    if (job.retryTimer) {
        clearTimeout(job.retryTimer);
        job.retryTimer = null;
    }
    if (typeof job.retryResolve === 'function') {
        const res = job.retryResolve;
        job.retryResolve = null;
        try { res(); } catch (_) { }
    }
    if (job.abortController) {
        try { job.abortController.abort(); } catch (_) { }
        job.abortController = null;
    }
}

function pauseJob(job) {
    if (!job || job.cancelled || job.error || job.paused || job.completing) {
        return false;
    }
    if (job.status === 'uploading' && job.totalChunks <= 1) {
        return false;
    }
    job.paused = true;
    job.status = 'paused';
    job.retrying = false;
    abortUploadJob(job);
    return true;
}

export function pauseUploadJob(ctrl, jobId, deferRender = false) {
    const job = ctrl.uploadJobs.find((j) => j.id === jobId);
    if (!pauseJob(job)) {
        return false;
    }
    if (!deferRender) {
        ctrl.renderUploadQueue();
    }
    return true;
}

export function resumeUploadJob(ctrl, jobId) {
    const job = ctrl.uploadJobs.find((j) => j.id === jobId);
    if (!job || job.cancelled || job.preFlightError) {
        return;
    }
    job.paused = false;
    job.error = null;
    job.retryCount = 0;
    job.retrying = false;
    job.status = 'queued';
    ctrl.pumpUploadQueue();
    ctrl.renderUploadQueue();
}

function stopAndNotifyCancelledJob(ctrl, job) {
    const shouldCleanupServer = !job.directUpload
        && job.totalChunks > 1
        && !job.preFlightError
        && (job.chunkIndex > 0 || job.status === 'uploading' || job.status === 'paused' || Boolean(job.error));
    job.cancelled = true;
    job.paused = false;
    job.status = 'cancelled';
    abortUploadJob(job);

    const directToken = job.directMultipart?.completionToken || job.directSingle?.completionToken;
    if (directToken) {
        abortPresignedMultipartUpload(ctrl, directToken, typeof job.volume === 'string' ? job.volume : (ctrl.volumeValue || ''), Boolean(ctrl.isDisconnected), '', typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || ''));
    }
    job.directSingle = null;
    job.directMultipart = null;

    if (shouldCleanupServer && (ctrl._getApiUrl?.('actionUrlValue') ?? ctrl.actionUrlValue)) {
        const abortPayload = {
            uploadId: job.id,
            profile: typeof job.profile === 'string' ? job.profile : (ctrl.profileValue || ''),
            volume: typeof job.volume === 'string' ? job.volume : (ctrl.volumeValue || ''),
            locale: typeof job.locale === 'string' ? job.locale : (ctrl.localeValue || ''),
        };
        if (job.targetDir) {
            abortPayload.path = job.targetDir;
        }
        ctrl.callAction('abortUpload', abortPayload, { silent: true });
    }
}

export function cancelUploadJob(ctrl, jobId) {
    const job = ctrl.uploadJobs.find((j) => j.id === jobId);
    if (!job) {
        return;
    }
    ctrl.uploadJobs = ctrl.uploadJobs.filter((j) => j.id !== jobId);
    stopAndNotifyCancelledJob(ctrl, job);
    ctrl.renderUploadQueue();
}

export function pauseAllUploads(ctrl) {
    let anyPaused = false;
    for (const job of ctrl.uploadJobs) {
        if (!job.cancelled && !job.error && !job.paused && !job.completing && (job.totalChunks > 1 || job.status === 'queued')) {
            if (pauseJob(job)) {
                anyPaused = true;
            }
        }
    }
    if (anyPaused) {
        ctrl.renderUploadQueue();
    }
}

export function cancelAllUploads(ctrl) {
    if (ctrl.uploadJobs.length === 0) {
        return;
    }
    const toCancel = ctrl.uploadJobs.slice();
    ctrl.uploadJobs = [];
    for (const job of toCancel) {
        stopAndNotifyCancelledJob(ctrl, job);
    }
    ctrl.renderUploadQueue();
}
