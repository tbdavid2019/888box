// 图片处理工具类
import { Thumbnails, API, UI, Clipboard } from './utils.js';

export class ImageHandler {
    constructor(config, dom, previewState) {
        this.config = config;
        this.dom = dom;
        this.previewState = previewState;
        this.objectURLs = new Set();
        this.uploadQueue = [];
        this.urlInputTimeout = null;
        this.readers = new Set(); // 跟踪 FileReader
        this.xhrRequests = new Set(); // 跟踪 XHR 请求
    }

    // 设置所有事件监听器
    setupEventListeners() {
        // 质量控制
        this.dom.qualityInput.addEventListener('input', () => {
            this.dom.qualityOutput.textContent = this.dom.qualityInput.value;
            localStorage.setItem('imageQuality', this.dom.qualityInput.value);
        });

        // 文件上传
        this.dom.imageInput.addEventListener('change', () => {
            if (this.dom.imageInput.files.length > 0) {
                this.processFiles(this.dom.imageInput.files);
                this.dom.imageInput.value = '';
            } else {
                this.clearImageInfo();
            }
        });

        // 粘贴上传
        document.addEventListener('paste', event => {
            const files = Array.from(event.clipboardData?.items || [])
                .filter(item => item.kind === 'file' && (item.type.startsWith('image/') || item.type.startsWith('video/')))
                .map(item => item.getAsFile())
                .filter(file => file !== null);
            
            if (files.length > 0) this.processFiles(files);
        });

        // URL输入自动检测 (含 CJK IME 組字防護)
        let urlComposing = false;
        let urlLastCompEndAt = 0;
        const scheduleUrlAutoUpload = () => {
            clearTimeout(this.urlInputTimeout);
            if (urlComposing) return;
            const urlInput = this.dom.pasteOrUrlInput.value.trim();
            if (!urlInput) return;

            this.urlInputTimeout = setTimeout(() => {
                if (urlComposing || (urlLastCompEndAt && Date.now() - urlLastCompEndAt < 120)) return;
                try {
                    const url = new URL(urlInput);
                    if (url.protocol === 'http:' || url.protocol === 'https:') {
                        this.processUrls(urlInput);
                    }
                } catch (e) {}
            }, 500);
        };
        this.dom.pasteOrUrlInput.addEventListener('compositionstart', () => {
            urlComposing = true;
            clearTimeout(this.urlInputTimeout);
        });
        this.dom.pasteOrUrlInput.addEventListener('compositionend', () => {
            urlComposing = false;
            urlLastCompEndAt = Date.now();
            scheduleUrlAutoUpload();
        });
        this.dom.pasteOrUrlInput.addEventListener('blur', () => {
            urlComposing = false;
        });
        this.dom.pasteOrUrlInput.addEventListener('input', (event) => {
            if (event.isComposing || urlComposing) {
                clearTimeout(this.urlInputTimeout);
                return;
            }
            scheduleUrlAutoUpload();
        });

        // 阻止表单提交
        document.getElementById('uploadForm').addEventListener('submit', e => e.preventDefault());

        // 删除按钮
        this.dom.deleteImageButton.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            this.clearImageInfo();
        });

        // 复制按钮和链接
        document.querySelectorAll('.copy-tab-btn, .copy-link-display').forEach(element => {
            element.addEventListener('click', (e) => {
                e.stopPropagation();
                
                const type = element.getAttribute('data-type');
                if (e.ctrlKey || e.metaKey) {
                    Clipboard.copyAllUrls(
                        this.previewState.getAllUploadedUrls(),
                        type,
                        (msg) => UI.showNotification(msg),
                        (msg) => UI.showNotification(msg, 'error')
                    );
                } else {
                    Clipboard.copyImageUrl(
                        this.previewState.getCurrentUrl(),
                        type,
                        (msg) => UI.showNotification(msg),
                        (msg) => UI.showNotification(msg, 'error')
                    );
                }
            });
        });

        // 拖放上传
        this.dom.imageUploadBox.addEventListener('dragover', e => {
            e.preventDefault();
            this.dom.imageUploadBox.classList.add('dragover');
        });

        this.dom.imageUploadBox.addEventListener('dragleave', () => {
            this.dom.imageUploadBox.classList.remove('dragover');
        });

        this.dom.imageUploadBox.addEventListener('drop', e => {
            e.preventDefault();
            this.dom.imageUploadBox.classList.remove('dragover');
            
            const files = Array.from(e.dataTransfer?.files || [])
                .filter(file => file.type.startsWith('image/'));
            if (files.length > 0) this.processFiles(files);
        });
        
        // 页面卸载时清理
        window.addEventListener('beforeunload', () => this.cleanup());
    }

    clearImageInfo() {
        UI.clearImageInfo(this.dom);
        UI.updateLinkDisplays(null);
        this.updateSealButton(null, this.previewState.currentIndex);
        this.cleanup();
        UI.showNotification('圖片資訊已清除');
    }

    updateSealButton(urlData, imageIndex) {
        const sealButton = document.getElementById('imageSealButton');
        const image = this.previewState.images[imageIndex];
        if (!sealButton) return;
        sealButton.hidden = !urlData?.manage_token;
        sealButton.onclick = urlData?.manage_token
            ? () => window.SealUserControls?.open(urlData.id, urlData.manage_token, image?.file?.name || '圖片')
            : null;
    }

    processFiles(files) {
        const validFiles = Array.from(files).filter(file => this.validateFile(file));
        if (validFiles.length === 0) return;
        
        this.resetState();
        
        validFiles.forEach((file, index) => {
            this.previewState.addImage(file);
            this.uploadQueue.push({ file, index });
        });

        this.emitStatsUpdated();
        
        this.loadImagePreview(0);
        
        if ('requestIdleCallback' in window) {
            requestIdleCallback(() => {
                this.createThumbnails();
                this.uploadAllImages();
            }, { timeout: 500 });
        } else {
            setTimeout(() => {
                this.createThumbnails();
                this.uploadAllImages();
            }, 50);
        }
    }

    async processUrls(urlString) {
        const url = urlString.trim();
        if (!url) return UI.showNotification('請輸入有效的圖片連結', 'error');

        try {
            new URL(url);
        } catch {
            return UI.showNotification('無效的 URL 格式', 'error');
        }

        this.resetState();
        UI.updateProgressBar(this.dom.progressBar, this.dom.progressContainer, 'downloading');
        
        try {
            const file = await this.urlToFile(url);
            
            if (file && this.validateFile(file)) {
                this.previewState.addImage(file);
                this.uploadQueue.push({ file, index: 0 });
                this.emitStatsUpdated();
                this.loadImagePreview(0);
                this.showPreview(0);
                
                if ('requestIdleCallback' in window) {
                    requestIdleCallback(() => {
                        this.createThumbnails();
                        this.uploadAllImages();
                    }, { timeout: 500 });
                } else {
                    setTimeout(() => {
                        this.createThumbnails();
                        this.uploadAllImages();
                    }, 50);
                }
                
                this.dom.pasteOrUrlInput.value = '';
            } else {
                UI.hideProgressBar(this.dom.progressBar, this.dom.progressContainer);
                UI.showNotification('圖片驗證失敗', 'error');
            }
        } catch (error) {
            UI.hideProgressBar(this.dom.progressBar, this.dom.progressContainer);
            const errorMsg = error.message || '下載失敗';
            if (errorMsg.includes('CORS') || errorMsg.includes('Failed to fetch')) {
                UI.showNotification('下載失敗：目標網站可能設有防盜鏈或跨網域限制', 'error');
            } else if (errorMsg.includes('HTTP error')) {
                UI.showNotification(`下載失敗：${errorMsg}`, 'error');
            } else {
                UI.showNotification('下載失敗，請檢查連結是否正確或改用其他圖片', 'error');
            }
            console.error('URL下载错误:', error);
        }
    }

    resetState() {
        this.previewState.clear();
        this.uploadQueue = [];
        UI.uploadedCount = 0;
        this.emitStatsUpdated();
    }

    emitStatsUpdated() {
        window.dispatchEvent(new CustomEvent('image-upload-stats-updated'));
    }

    createThumbnails() {
        Thumbnails.create(this.previewState.images, this.previewState.currentIndex, (index) => {
            if (this.previewState.goTo(index)) {
                this.showPreview(index);
                Thumbnails.updateActive(index);
            }
        });
    }

    async urlToFile(url) {
        try {
            let response;
            try {
                response = await fetch(url, {
                    mode: 'cors',
                    credentials: 'omit',
                    referrerPolicy: 'no-referrer'
                });
            } catch (corsError) {
                console.warn('CORS 请求失败:', corsError);
                throw new Error('CORS: 目标网站不允许跨域访问，可能设置了防盗链');
            }
            
            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status} - ${response.statusText}`);
            }
            
            const blob = await response.blob();
            
            // 验证是否为有效的图片
            if (!blob.type.startsWith('image/')) {
                throw new Error('下载的内容不是有效的图片格式');
            }
            
            const urlPath = new URL(url).pathname;
            const filename = urlPath.substring(urlPath.lastIndexOf('/') + 1) || 'image.jpg';
            
            return new File([blob], filename, { type: blob.type });
        } catch (error) {
            console.error('URL转文件失败:', error);
            throw error;
        }
    }

    validateFile(file) {
        const isVideo = file.type.startsWith('video/');
        const isAllowedType = this.config.allowedTypes.includes(file.type) || isVideo;
        
        if (!isAllowedType) {
            UI.showNotification('不支援的檔案類型，請上傳圖片或影片檔案', 'error');
            return false;
        }

        const effectiveMaxSize = isVideo ? this.config.maxFileSize * 10 : this.config.maxFileSize;

        if (effectiveMaxSize > 0 && file.size > effectiveMaxSize) {
            const typeStr = isVideo ? '影片' : '圖片';
            UI.showNotification(`${typeStr} ${file.name} 超過大小限制，最大允許 ${this.formatMaxSize(effectiveMaxSize)}`, 'error');
            return false;
        }

        return true;
    }

    formatMaxSize(bytes) {
        if (bytes < 1024 * 1024) {
            return `${Math.max(1, Math.round(bytes / 1024))}KB`;
        }

        const mb = bytes / (1024 * 1024);
        const precision = mb < 10 ? 1 : 0;
        return `${mb.toFixed(precision)}MB`;
    }

    loadImagePreview(index) {
        const imgData = this.previewState.images[index];
        if (!imgData || imgData.preview) return;
        
        // 使用 URL.createObjectURL 以支援大型影片與圖片的快速預覽
        const objectURL = URL.createObjectURL(imgData.file);
        this.objectURLs.add(objectURL);
        this.previewState.setPreview(index, objectURL);
        if (index === this.previewState.currentIndex) {
            this.showPreview(index);
        }
    }

    showPreview(index) {
        const imgData = this.previewState.images[index];
        if (!imgData) return;
        
        if (!imgData.preview) {
            this.loadImagePreview(index);
            return;
        }

        this.dom.imagePreview.style.display = 'block';
        if (this.dom.imagePreview.src !== imgData.preview) {
            this.dom.imagePreview.src = imgData.preview;
        }
        
        this.dom.imagePreviewContainer.classList.add('active');
        this.dom.deleteImageButton.style.display = 'flex';
        UI.updateCopyButtonsState(true);
        Thumbnails.updateActive(index);
        
        const hasMultiple = this.previewState.images.length > 1;
        this.dom.imageCounter.textContent = hasMultiple ? `${index + 1} / ${this.previewState.images.length}` : '';
        this.dom.prevButton.style.display = hasMultiple ? 'flex' : 'none';
        this.dom.nextButton.style.display = hasMultiple ? 'flex' : 'none';

        this.displayImageInfo(imgData.file);
        
        const status = this.previewState.getUploadStatus(index);
        if (status === 'completed') {
            const urlData = this.previewState.getUploadedUrl(index);
            if (urlData) {
                UI.updateCompressedInfo(this.dom, urlData);
                UI.updateLinkDisplays(urlData);
                this.updateSealButton(urlData, index);
            }
        } else {
            UI.updateLinkDisplays(null);
            this.updateSealButton(null, index);
        }
        
        if ('requestIdleCallback' in window) {
            requestIdleCallback(() => this.preloadAdjacentImages(index), { timeout: 2000 });
        } else {
            setTimeout(() => this.preloadAdjacentImages(index), 100);
        }
    }

    preloadAdjacentImages(index) {
        [index + 1, index - 1].forEach(i => {
            if (i >= 0 && i < this.previewState.images.length) this.loadImagePreview(i);
        });
    }

    displayImageInfo(file) {
        this.dom.originalSize.textContent = `${(file.size / 1024).toFixed(2)} KB`;
        
        const objectURL = URL.createObjectURL(file);
        this.objectURLs.add(objectURL);
        
        const img = new Image();
        const cleanup = () => {
            URL.revokeObjectURL(objectURL);
            this.objectURLs.delete(objectURL);
        };
        
        img.onload = () => {
            this.dom.originalWidth.textContent = `${img.width} × ${img.height}`;
            this.dom.originalHeight.textContent = '';
            cleanup();
        };
        img.onerror = cleanup;
        img.src = objectURL;
    }

    uploadAllImages() {
        const password = document.getElementById('imagePassword')?.value || '';
        this.uploadQueue.forEach(({ file, index }) => {
            const xhr = API.uploadImage(
                file,
                this.dom.qualityInput.value,
                index,
                password,
                (e, idx) => this.handleUploadProgress(e, idx),
                (xhr, idx) => {
                    this.xhrRequests.delete(xhr);
                    this.handleUploadResponse(xhr, idx);
                }
            );
            this.xhrRequests.add(xhr);
        });
    }

    handleUploadProgress(event, imageIndex) {
        this.previewState.setUploadStatus(imageIndex, 'uploading');
        UI.updateProgressBar(
            this.dom.progressBar,
            this.dom.progressContainer,
            event,
            imageIndex,
            this.previewState.images.length
        );
    }

    handleUploadResponse(xhr, imageIndex) {
        let response;
        try {
            response = JSON.parse(xhr.responseText);
        } catch (error) {
            return this.handleUploadError('解析伺服器回應失敗', imageIndex);
        }
        
        if (xhr.status !== 200 || response.message || response.error) {
            return this.handleUploadError(response.error || response.message || '上傳失敗', imageIndex);
        }
        
        if (response.data?.url) {
            UI.uploadedCount++;
            this.previewState.setUploadedUrl(imageIndex, response.data);
            window.UploadStats.increment('image');
            window.UploadHistory.add('image', {
                url: response.data.share_url || response.data.url,
                previewUrl: response.data.url,
                rawUrl: response.data.url,
                shareUrl: response.data.share_url || '',
                filename: this.previewState.images[imageIndex]?.file?.name || response.data.url.split('/').pop(),
                createdAt: new Date().toISOString()
            });
            window.dispatchEvent(new CustomEvent('image-upload-history-updated'));
            this.emitStatsUpdated();
            Thumbnails.updateStatus(imageIndex, 'completed');
            
            if (imageIndex === this.previewState.currentIndex) {
                UI.updateCompressedInfo(this.dom, response.data);
                UI.updateLinkDisplays(response.data);
                this.updateSealButton(response.data, imageIndex);
            }
            
            if (UI.uploadedCount === this.previewState.images.length) {
                UI.showNotification(`成功上傳 ${UI.uploadedCount} 張圖片`);
                UI.uploadedCount = 0;
                UI.hideProgressBar(this.dom.progressBar, this.dom.progressContainer);
            }
        }
    }

    handleUploadError(message, imageIndex) {
        UI.showNotification(message, 'error');
        this.previewState.setUploadStatus(imageIndex, 'error');
        Thumbnails.updateStatus(imageIndex, 'error');
        UI.hideProgressBar(this.dom.progressBar, this.dom.progressContainer);
    }

    nextImage() {
        if (this.previewState.next()) this.showPreview(this.previewState.currentIndex);
    }

    prevImage() {
        if (this.previewState.prev()) this.showPreview(this.previewState.currentIndex);
    }

    cleanup() {
        this.xhrRequests.forEach(xhr => {
            if (xhr.readyState !== 4) xhr.abort();
        });
        this.xhrRequests.clear();
        
        this.readers.forEach(reader => {
            if (reader.readyState === 1) reader.abort();
        });
        this.readers.clear();
        
        this.objectURLs.forEach(url => URL.revokeObjectURL(url));
        this.objectURLs.clear();
        
        this.previewState.clear();
        this.uploadQueue = [];
        UI.uploadedCount = 0;
        clearTimeout(this.urlInputTimeout);
        
        this.dom.imagePreviewContainer.classList.remove('active');
        this.dom.imagePreview.removeAttribute('src');
        UI.updateCopyButtonsState(false);
        Thumbnails.clear();
        this.emitStatsUpdated();
    }
}
