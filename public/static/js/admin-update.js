(function () {
    'use strict';

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function toast(message, type) {
        if (window.NorthmuAdmin && window.NorthmuAdmin.toast) {
            window.NorthmuAdmin.toast(message, type || 'info');
        }
    }

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function () {
        var hero = document.getElementById('nmUpdateHero');
        var icon = document.getElementById('nmUpdateIcon');
        var title = document.getElementById('nmUpdateTitle');
        var meta = document.getElementById('nmUpdateMeta');
        var sourceBadge = document.getElementById('nmUpdateSource');
        var hint = document.getElementById('nmUpdateHint');
        var checkButton = document.getElementById('nmUpdateCheck');
        var applyButton = document.getElementById('nmUpdateApply');
        var downloadButton = document.getElementById('nmUpdateDownload');
        var skipButton = document.getElementById('nmUpdateSkip');
        var releaseLink = document.getElementById('nmUpdateRelease');
        var unavailable = document.getElementById('nmUpdateUnavailable');
        var progressCard = document.getElementById('nmUpdateProgressCard');
        var progressPercent = document.getElementById('nmUpdateProgressPercent');
        var progressBar = document.getElementById('nmUpdateProgressBar');
        var progressStage = document.getElementById('nmUpdateProgressStage');
        var progressMessage = document.getElementById('nmUpdateProgressMessage');
        var progressError = document.getElementById('nmUpdateProgressError');
        var progressHint = document.getElementById('nmUpdateProgressHint');
        var notesCard = document.getElementById('nmUpdateNotesCard');
        var notesMeta = document.getElementById('nmUpdateNotesMeta');
        var notesBody = document.getElementById('nmUpdateNotes');
        var skippedLabel = document.getElementById('nmSkippedVersion');
        var statLatest = document.getElementById('nmStatLatest');
        var statChecked = document.getElementById('nmStatChecked');
        var latestLabel = document.getElementById('nmLatestVersion');
        var checkedLabel = document.getElementById('nmCheckedAt');

        if (!hero || !checkButton) return;

        var latestVersion = '';
        var currentVersion = '';
        var hasUpdate = false;
        var skippedNow = false;
        var applying = false;
        var finishing = false;
        var pollTimer = null;
        var pollFailures = 0;
        var autoStatus = window.NM_AUTO_UPDATE || { ok: true, reason: '' };

        var stageLabels = {
            queued: '升级任务已排队',
            precheck: '检查升级条件',
            maintenance: '进入维护模式',
            download: '下载安装包',
            verify: '校验安装包',
            backup: '备份当前代码',
            apply: '写入新版本文件',
            cleanup: '清理缓存',
            rollback: '回滚中',
            done: '升级完成',
            failed: '升级失败'
        };

        function setIcon(kind) {
            if (!icon) return;
            if (kind === 'loading') {
                icon.innerHTML = '<span class="nm-update-spinner"></span>';
            } else if (kind === 'latest') {
                icon.innerHTML = '<i class="ti ti-circle-check"></i>';
            } else if (kind === 'update') {
                icon.innerHTML = '<i class="ti ti-rocket"></i>';
            } else if (kind === 'skipped') {
                icon.innerHTML = '<i class="ti ti-history"></i>';
            } else if (kind === 'error') {
                icon.innerHTML = '<i class="ti ti-alert-circle"></i>';
            } else {
                icon.innerHTML = '<i class="ti ti-cloud-download"></i>';
            }
        }

        function setHeroState(kind) {
            hero.classList.remove('is-latest', 'is-error', 'is-skipped');
            if (kind === 'latest') hero.classList.add('is-latest');
            if (kind === 'error') hero.classList.add('is-error');
            if (kind === 'skipped') hero.classList.add('is-skipped');
        }

        function setText(el, value) {
            if (el) el.textContent = value;
        }

        function setVersions(latest, checked) {
            var latestText = latest ? 'v' + latest : '—';
            setText(statLatest, latestText);
            setText(latestLabel, latestText);
            if (checked !== undefined) {
                setText(statChecked, checked);
                setText(checkedLabel, checked);
            }
        }

        function setSource(label) {
            if (!sourceBadge) return;
            if (!label) {
                sourceBadge.classList.add('d-none');
                return;
            }
            sourceBadge.classList.remove('d-none');
            sourceBadge.textContent = '来源：' + label;
        }

        function showUnavailable() {
            if (!unavailable) return;
            if (autoStatus.ok) {
                unavailable.classList.add('d-none');
                return;
            }
            unavailable.textContent = '自动升级不可用：' + (autoStatus.reason || '服务器环境不满足要求') + '。请使用「手动下载」覆盖升级。';
            unavailable.classList.remove('d-none');
        }

        function hideUnavailable() {
            if (unavailable) unavailable.classList.add('d-none');
        }

        function syncBusy() {
            if (applyButton) {
                applyButton.disabled = applying || !autoStatus.ok;
                applyButton.classList.toggle('d-none', applying || !hasUpdate || !autoStatus.ok);
            }
            if (skipButton) {
                skipButton.disabled = applying;
                skipButton.classList.toggle('d-none', applying || !hasUpdate || skippedNow);
            }
            checkButton.disabled = applying;
        }

        function formatSize(bytes) {
            bytes = Number(bytes) || 0;
            if (bytes <= 0) return '';
            if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(0) + ' KB';
            return (bytes / 1048576).toFixed(1) + ' MB';
        }

        function formatDate(value) {
            if (!value) return '';
            var date = new Date(value);
            if (isNaN(date.getTime())) return String(value);
            return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-'
                + String(date.getDate()).padStart(2, '0') + ' ' + String(date.getHours()).padStart(2, '0') + ':'
                + String(date.getMinutes()).padStart(2, '0');
        }

        function stripInlineMarkdown(text) {
            return text
                .replace(/\*\*([^*]+)\*\*/g, '$1')
                .replace(/`([^`]+)`/g, '$1')
                .replace(/\[([^\]]+)\]\((https?:[^)]+)\)/g, '$1');
        }

        function renderNotesText(notes) {
            notesBody.textContent = '';
            notes.replace(/\r\n/g, '\n').split('\n').forEach(function (line) {
                var text = line.trim();
                if (!text) {
                    var gap = document.createElement('div');
                    gap.className = 'nm-update-notes-gap';
                    notesBody.appendChild(gap);
                    return;
                }
                var heading = text.match(/^#{1,6}\s+(.+)$/);
                if (heading) {
                    var head = document.createElement('div');
                    head.className = 'nm-update-notes-heading';
                    head.textContent = stripInlineMarkdown(heading[1]);
                    notesBody.appendChild(head);
                    return;
                }
                var bullet = text.match(/^[-*]\s+(.+)$/);
                var numbered = text.match(/^(\d+)\.\s+(.+)$/);
                var row = document.createElement('div');
                if (bullet) {
                    row.className = 'nm-update-notes-item';
                    row.textContent = '• ' + stripInlineMarkdown(bullet[1]);
                } else if (numbered) {
                    row.className = 'nm-update-notes-item';
                    row.textContent = numbered[1] + '. ' + stripInlineMarkdown(numbered[2]);
                } else {
                    row.className = 'nm-update-notes-line';
                    row.textContent = stripInlineMarkdown(text);
                }
                notesBody.appendChild(row);
            });
        }

        function renderNotes(data) {
            if (!notesCard || !notesBody) return;
            var notes = (data.notes || '').trim();
            if (!notes) {
                notesCard.classList.add('d-none');
                return;
            }
            renderNotesText(notes);
            if (notesMeta) {
                var metaText = 'v' + data.latest;
                if (data.published_at) metaText += ' · 发布于 ' + formatDate(data.published_at);
                notesMeta.textContent = metaText;
            }
            notesCard.classList.remove('d-none');
        }

        function hideActions() {
            if (applyButton) applyButton.classList.add('d-none');
            if (downloadButton) downloadButton.classList.add('d-none');
            if (skipButton) skipButton.classList.add('d-none');
        }

        function render(data) {
            latestVersion = data.latest || '';
            currentVersion = data.current || currentVersion;
            hasUpdate = !!data.has_update;
            skippedNow = !!data.skipped;
            if (data.auto_update) autoStatus = data.auto_update;

            setHeroState('');
            setIcon('update');
            setSource(data.source_label || (data.source === 'gitee' ? 'Gitee' : 'GitHub'));
            setVersions(data.latest, data.checked_at || '—');

            if (data.download_url) {
                downloadButton.href = data.download_url;
                var size = formatSize(data.download_size);
                downloadButton.innerHTML = '<i class="ti ti-download me-1"></i>手动下载' + (size ? '（' + size + '）' : '');
            }

            if (data.has_update) {
                if (data.skipped) {
                    setHeroState('skipped');
                    setIcon('skipped');
                    title.textContent = '已跳过 v' + data.latest;
                    meta.textContent = '当前 v' + data.current + '，该版本已跳过，后续新版本仍会提示';
                    hint.textContent = '仍可点击「立即更新」安装该版本；自动升级会先备份当前代码。';
                    if (skipButton) skipButton.classList.add('d-none');
                } else {
                    title.textContent = '发现新版本 v' + data.latest;
                    meta.textContent = '当前 v' + data.current + (data.published_at ? ' · 发布于 ' + formatDate(data.published_at) : '');
                    hint.textContent = autoStatus.ok
                        ? '点击「立即更新」由服务器自动下载并安装；升级期间开启维护模式，完成后自动刷新。'
                        : '服务器环境不满足自动升级条件，请使用「手动下载」覆盖升级。';
                    if (skipButton) skipButton.classList.toggle('d-none', false);
                }

                if (applyButton) {
                    applyButton.innerHTML = '<i class="ti ti-rocket me-1"></i>立即更新到 v' + data.latest;
                    applyButton.classList.toggle('d-none', !autoStatus.ok);
                }
                if (downloadButton) downloadButton.classList.toggle('d-none', !data.download_url);
                if (skipButton) skipButton.classList.toggle('d-none', !!data.skipped);

                if (autoStatus.ok) {
                    hideUnavailable();
                } else {
                    showUnavailable();
                }

                renderNotes(data);
            } else {
                setHeroState('latest');
                setIcon('latest');
                title.textContent = '已是最新版本 v' + data.current;
                meta.textContent = data.published_at
                    ? '最新发行版 v' + data.latest + ' · 发布于 ' + formatDate(data.published_at)
                    : '最新发行版 v' + data.latest;
                hint.textContent = '暂无可用更新，可稍后再次检测。';
                hideActions();
                hideUnavailable();
                renderNotes(data);
            }

            if (data.release_url) {
                releaseLink.href = data.release_url;
            }
            if (skippedLabel) {
                skippedLabel.textContent = data.skipped_version || '无';
            }

            syncBusy();
        }

        function showError(message) {
            setHeroState('error');
            setIcon('error');
            setSource('');
            hideActions();
            hideUnavailable();
            setText(statLatest, '—');
            setText(latestLabel, '—');
            setText(statChecked, '检测失败');
            setText(checkedLabel, '检测失败');
            title.textContent = '检测更新失败';
            meta.textContent = message || '无法获取发行版信息';
            hint.textContent = '请检查服务器网络或稍后重试；Gitee 不可用时会自动尝试 GitHub。';
            if (notesCard) notesCard.classList.add('d-none');
            syncBusy();
        }

        function check(force) {
            hasUpdate = false;
            checkButton.disabled = true;
            setHeroState('');
            setIcon('loading');
            hideActions();
            setSource('');
            setText(statLatest, '检测中…');
            setText(latestLabel, '检测中…');
            setText(statChecked, '检测中…');
            setText(checkedLabel, '—');
            title.textContent = '正在检测更新…';
            meta.textContent = force
                ? '正在重新获取 Gitee / GitHub 最新发行版'
                : '正在通过 Gitee 获取最新发行版，失败时自动切换 GitHub';
            hint.textContent = '检测通常在数秒内完成。';

            fetch('/admin/update/check?force=' + (force ? '1' : '0'), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json().then(function (payload) {
                    return { ok: response.ok, payload: payload };
                });
            }).then(function (result) {
                var payload = result.payload || {};
                if (!result.ok || payload.code !== 0) {
                    showError(payload.msg || '检测更新失败');
                    return;
                }
                var data = payload.data || {};
                if (data.active_job && data.active_job.job && !data.active_job.finished && !data.active_job.stale) {
                    beginPolling(data.active_job.job, data.active_job.version);
                    return;
                }
                render(data);
                if (data.fallback_reason) {
                    hint.textContent = data.fallback_reason + (data.checked_at ? ' · 检测于 ' + data.checked_at : '');
                }
            }).catch(function () {
                showError('网络请求失败，请检查网络后重试');
            }).finally(function () {
                if (!applying) checkButton.disabled = false;
            });
        }

        function showProgress(status) {
            if (!progressCard) return;
            progressCard.classList.remove('d-none');

            var percent = Number(status.percent);
            if (!isFinite(percent)) percent = 0;
            percent = Math.max(0, Math.min(100, Math.round(percent)));

            if (progressPercent) progressPercent.textContent = percent + '%';
            if (progressBar) {
                progressBar.style.width = percent + '%';
                progressBar.setAttribute('aria-valuenow', String(percent));
            }
            if (progressStage) {
                progressStage.textContent = status.message || stageLabels[status.stage] || '升级进行中…';
            }
            if (progressMessage) {
                var parts = [];
                if (status.from && status.version) parts.push('v' + status.from + ' → v' + status.version);
                if (status.backup) parts.push('备份：' + status.backup);
                progressMessage.textContent = parts.join(' · ') || '正在后台执行，请保持页面打开';
            }

            if (progressError) {
                if (status.finished && status.success === false) {
                    progressError.textContent = status.error || '升级失败，请查看 runtime/update 日志';
                    progressError.classList.remove('d-none');
                } else {
                    progressError.classList.add('d-none');
                }
            }
        }

        function stopPolling() {
            if (pollTimer) {
                window.clearInterval(pollTimer);
                pollTimer = null;
            }
        }

        function beginPolling(job, version) {
            if (!job) return;
            applying = true;
            finishing = false;
            latestVersion = version || latestVersion;
            stopPolling();
            pollFailures = 0;
            if (version) {
                setText(statLatest, 'v' + version);
                setText(latestLabel, 'v' + version);
            }
            syncBusy();

            progressCard.classList.remove('d-none');
            setHeroState('');
            setIcon('loading');
            title.textContent = '正在升级到 v' + (version || latestVersion);
            meta.textContent = '升级任务已启动，页面会自动显示进度';
            hint.textContent = '升级期间站点处于维护模式；请保持页面打开，完成后会自动刷新。';
            hideUnavailable();
            if (progressHint) progressHint.textContent = '升级期间站点进入维护模式，后台仍可访问；完成后页面会自动刷新。';

            poll(job);
            pollTimer = window.setInterval(function () {
                poll(job);
            }, 1500);
        }

        function poll(job) {
            fetch('/admin/update/progress?job=' + encodeURIComponent(job), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json().then(function (payload) {
                    return { ok: response.ok, payload: payload };
                });
            }).then(function (result) {
                var payload = result.payload || {};
                if (!result.ok || payload.code !== 0) {
                    throw new Error(payload.msg || '无法获取升级进度');
                }
                pollFailures = 0;
                var status = payload.data || {};
                showProgress(status);
                if (status.stale && !status.finished) {
                    stopPolling();
                    status.finished = true;
                    status.success = false;
                    status.error = '升级进程长时间无响应，可能已中断。请刷新页面检查，或查看 runtime/update 日志；必要时使用手动下载。';
                    finishFailure(status);
                    return;
                }
                if (status.finished) {
                    stopPolling();
                    if (status.success) {
                        finishSuccess(status);
                    } else {
                        finishFailure(status);
                    }
                }
            }).catch(function () {
                pollFailures++;
                if (pollFailures === 10 && progressMessage) {
                    progressMessage.textContent = '服务器正在替换文件，继续等待进度…';
                }
                if (pollFailures >= 40) {
                    stopPolling();
                    applying = false;
                    syncBusy();
                    if (progressError) {
                        progressError.textContent = '无法获取升级进度。请刷新页面查看结果，或查看 runtime/update 日志。';
                        progressError.classList.remove('d-none');
                    }
                    toast('升级进度获取失败，请刷新页面确认结果', 'danger');
                }
            });
        }

        function finishSuccess(status) {
            if (finishing) return;
            finishing = true;
            applying = false;
            syncBusy();
            status.finished = true;
            status.success = true;
            status.percent = 100;
            status.message = '升级完成，正在刷新页面…';
            showProgress(status);
            if (progressError) progressError.classList.add('d-none');
            if (progressHint) progressHint.textContent = '新版本已写入，正在刷新 PHP 缓存并重新加载页面。';
            toast('升级完成，页面即将刷新', 'success');

            fetch('/admin/update/finalize', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }).catch(function () {
                return null;
            }).finally(function () {
                window.setTimeout(function () {
                    window.location.reload();
                }, 600);
            });
        }

        function finishFailure(status) {
            applying = false;
            finishing = false;
            syncBusy();

            showProgress(status);
            setHeroState('error');
            setIcon('error');
            title.textContent = '升级失败';
            meta.textContent = status.error || '未能完成自动升级';
            hint.textContent = '代码已自动回滚（如已开始写入）；可重新检测后重试，或使用「手动下载」。';
            if (progressHint) {
                progressHint.textContent = '备份文件保留在 data/backups/，如需人工恢复可按发行版说明操作。';
            }
            toast('升级失败：' + (status.error || '请查看日志'), 'danger');
        }

        function resumeActive() {
            return fetch('/admin/update/progress', {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json();
            }).then(function (payload) {
                if (!payload || payload.code !== 0) return false;
                var status = payload.data || {};
                if (status.job && !status.finished && !status.stale) {
                    beginPolling(status.job, status.version);
                    showProgress(status);
                    return true;
                }
                return false;
            }).catch(function () {
                return false;
            });
        }

        function postForm(url, body) {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body
            }).then(function (response) {
                return response.json();
            });
        }

        function runApply() {
            if (applying || !latestVersion) return;
            applying = true;
            finishing = false;
            syncBusy();

            setHeroState('');
            setIcon('loading');
            title.textContent = '正在创建升级任务…';
            meta.textContent = 'v' + currentVersion + ' → v' + latestVersion;
            hint.textContent = '即将开启维护模式并下载安装包，请保持页面打开。';
            hideUnavailable();

            showProgress({
                stage: 'queued',
                message: '正在创建升级任务…',
                percent: 2,
                from: currentVersion,
                version: latestVersion
            });

            postForm('/admin/update/apply', '').then(function (payload) {
                if (!payload || payload.code !== 0) {
                    throw new Error((payload && payload.msg) || '升级启动失败');
                }
                toast(payload.msg || '升级任务已启动', 'success');
                beginPolling(payload.data.job, payload.data.version);
            }).catch(function (error) {
                var reason = error && error.message ? error.message : '升级启动失败';
                applying = false;
                syncBusy();
                showProgress({
                    stage: 'failed',
                    message: '升级未能启动',
                    percent: 0,
                    finished: true,
                    success: false,
                    error: reason,
                    from: currentVersion,
                    version: latestVersion
                });
                setHeroState('error');
                setIcon('error');
                title.textContent = '升级未能启动';
                meta.textContent = reason;
                hint.textContent = '可稍后重试，或使用「手动下载」覆盖升级。';
                toast(reason, 'danger');
            }).finally(function () {
                if (!applying) syncBusy();
            });
        }

        if (applyButton) {
            applyButton.addEventListener('click', function () {
                if (!latestVersion || applying) return;
                var message = '服务器将自动下载并安装 v' + latestVersion + '。升级期间站点进入维护模式，当前代码备份到 data/backups，完成后页面自动刷新。data/ 与 public/uploads/ 不会被覆盖。';
                if (window.NorthmuUI && window.NorthmuUI.confirm) {
                    window.NorthmuUI.confirm({
                        anchor: applyButton,
                        title: '自动升级到 v' + latestVersion,
                        message: message,
                        tone: 'warning',
                        confirmText: '开始升级',
                        cancelText: '取消'
                    }).then(function (ok) {
                        if (ok) runApply();
                    });
                    return;
                }
                if (window.confirm(message)) {
                    runApply();
                }
            });
        }

        checkButton.addEventListener('click', function () {
            check(true);
        });

        if (skipButton) {
            skipButton.addEventListener('click', function () {
                if (!latestVersion) return;
                var message = '确定跳过 v' + latestVersion + '？跳过只影响该版本，后续新版本仍会提示。';
                var run = function () {
                    skipButton.disabled = true;
                    postForm('/admin/update/skip', 'version=' + encodeURIComponent(latestVersion)).then(function (payload) {
                        if (!payload || payload.code !== 0) {
                            throw new Error((payload && payload.msg) || '操作失败');
                        }
                        setHeroState('skipped');
                        setIcon('skipped');
                        skippedNow = true;
                        title.textContent = '已跳过 v' + latestVersion;
                        meta.textContent = '该版本已跳过，后续新版本仍会提示';
                        hint.textContent = '仍可点击「立即更新」安装该版本；自动升级会先备份当前代码。';
                        skipButton.classList.add('d-none');
                        if (skippedLabel) skippedLabel.textContent = latestVersion;
                        toast(payload.msg || '已跳过该版本', 'success');
                    }).catch(function (error) {
                        toast(error && error.message ? error.message : '操作失败', 'danger');
                    }).finally(function () {
                        skipButton.disabled = false;
                    });
                };

                if (window.NorthmuUI && window.NorthmuUI.confirm) {
                    window.NorthmuUI.confirm({
                        anchor: skipButton,
                        title: '跳过此版本',
                        message: message,
                        tone: 'warning',
                        confirmText: '跳过',
                        cancelText: '取消'
                    }).then(function (ok) {
                        if (ok) run();
                    });
                    return;
                }
                if (window.confirm(message)) {
                    run();
                }
            });
        }

        resumeActive().then(function (active) {
            if (!active) check(false);
        });
    });
})();
