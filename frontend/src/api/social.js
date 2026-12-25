import { api } from './client';

export const socialApi = {
    overview: (platform) => api.get('/social/overview', { params: platform ? { platform } : {} }).then((r) => r.data.data),

    listBrands: () => api.get('/social/brands').then((r) => r.data.data),
    getBrandAnalytics: (id, refresh = false) =>
        api.get(`/social/brands/${id}/analytics`, { params: refresh ? { refresh: 1 } : {} }).then((r) => r.data.data),
    createBrand: (payload) => api.post('/social/brands', payload).then((r) => r.data.data),
    updateBrand: (id, payload) => api.put(`/social/brands/${id}`, payload).then((r) => r.data.data),
    deleteBrand: (id) => api.delete(`/social/brands/${id}`),

    listAccounts: (params) => api.get('/social/accounts', { params }).then((r) => r.data.data),
    getAccountAnalytics: (id, refresh = false) =>
        api.get(`/social/accounts/${id}/analytics`, { params: refresh ? { refresh: 1 } : {} }).then((r) => r.data.data),
    getVideoAnalytics: (accountId, videoId, refresh = false) =>
        api
            .get(`/social/accounts/${accountId}/videos/${videoId}/analytics`, { params: refresh ? { refresh: 1 } : {} })
            .then((r) => r.data.data),
    getReelWatch: (accountId, days = 30) =>
        api.get(`/social/accounts/${accountId}/reel-watch`, { params: { days } }).then((r) => r.data.data),
    getVideoRetention: (accountId, videoId, refresh = false, durationSeconds = null) =>
        api
            .get(`/social/accounts/${accountId}/videos/${videoId}/retention`, {
                params: {
                    ...(refresh ? { refresh: 1 } : {}),
                    ...(durationSeconds ? { duration_seconds: durationSeconds } : {}),
                },
            })
            .then((r) => r.data.data),
    replyToVideoComment: (accountId, videoId, commentId, text) =>
        api
            .post(`/social/accounts/${accountId}/videos/${videoId}/comments/reply`, {
                comment_id: commentId,
                text,
            })
            .then((r) => r.data.data),
    createAccount: (payload) => api.post('/social/accounts', payload).then((r) => r.data.data),
    updateAccount: (id, payload) => api.put(`/social/accounts/${id}`, payload).then((r) => r.data.data),
    syncAccount: (id) => api.post(`/social/accounts/${id}/sync`).then((r) => r.data.data),
    syncAllAccounts: () => api.post('/social/accounts/sync-all').then((r) => r.data.data),
    getOAuthUrl: (platform) => api.get(`/social/oauth/${platform}/url`).then((r) => r.data.data),
    deleteAccount: (id) => api.delete(`/social/accounts/${id}`),

    listContents: (params) => api.get('/social/contents', { params }).then((r) => r.data.data),
    getContent: (id) => api.get(`/social/contents/${id}`).then((r) => r.data.data),

    listStories: (params) => api.get('/social/stories', { params }).then((r) => r.data.data),
    getStory: (id) => api.get(`/social/stories/${id}`).then((r) => r.data.data),
    createStory: (payload) => api.post('/social/stories', payload).then((r) => r.data.data),
    updateStory: (id, payload) => api.put(`/social/stories/${id}`, payload).then((r) => r.data),
    deleteStory: (id) => api.delete(`/social/stories/${id}`),
    createStoryPosts: (id, posts) => api.post(`/social/stories/${id}/posts`, { posts }).then((r) => r.data.data),
    linkStoryPosts: (id, post_ids, force = false) =>
        api.post(`/social/stories/${id}/link-posts`, { post_ids, force }).then((r) => r.data.data),
    unlinkStoryPost: (postId) =>
        api.delete(`/social/contents/${postId}/unlink-story`).then((r) => r.data.data),
    createContent: (payload) => api.post('/social/contents', payload).then((r) => r.data.data),
    updateContent: (id, payload) => api.put(`/social/contents/${id}`, payload).then((r) => r.data.data),
    deleteContent: (id) => api.delete(`/social/contents/${id}`),
    shareContent: (id, payload) => api.post(`/social/contents/${id}/share`, payload).then((r) => r.data.data),
    updateFirstComment: (id, payload) => api.post(`/social/contents/${id}/first-comment`, payload).then((r) => r.data.data),
    prePublishCheck: (id) => api.post(`/social/contents/${id}/pre-publish-check`).then((r) => r.data.data),
    detectProductionStage: (id) => api.post(`/social/contents/${id}/detect-stage`).then((r) => r.data.data),

    listKeywords: (params) => api.get('/social/keywords', { params }).then((r) => r.data.data),
    deleteKeyword: (id) => api.delete(`/social/keywords/${id}`),

    listCompetitors: (params) => api.get('/social/competitors', { params }).then((r) => r.data.data),
    getCompetitor: (id, refresh = false) =>
        api.get(`/social/competitors/${id}`, { params: refresh ? { refresh: 1 } : {} }).then((r) => r.data.data),
    createCompetitor: (payload) => api.post('/social/competitors', payload).then((r) => r.data.data),
    syncCompetitor: (id) => api.post(`/social/competitors/${id}/sync`).then((r) => r.data.data),
    deleteCompetitor: (id) => api.delete(`/social/competitors/${id}`),

    listIdeas: (params) => api.get('/social/ideas', { params }).then((r) => r.data.data),
    updateIdeaStatus: (id, status) => api.patch(`/social/ideas/${id}/status`, { status }).then((r) => r.data.data),
    deleteIdea: (id) => api.delete(`/social/ideas/${id}`),
    deleteTemplateIdeas: () => api.delete('/social/ideas/templates').then((r) => r.data.data),
    convertIdea: (id, social_account_id) => api.post(`/social/ideas/${id}/convert`, { social_account_id }).then((r) => r.data.data),
    getBestPostingTimes: (params) => api.get('/social/best-posting-times', { params }).then((r) => r.data.data),

    getDriveStatus: () => api.get('/social/drive/status').then((r) => r.data.data),
    getDriveOAuthUrl: () => api.get('/social/drive/oauth/url').then((r) => r.data.data),
    listDriveFiles: (params) => api.get('/social/drive/files', { params }).then((r) => r.data.data),
    createDriveFolder: (name, parent_folder_id = null) =>
        api.post('/social/drive/folders', { name, ...(parent_folder_id ? { parent_folder_id } : {}) }).then((r) => r.data.data),
    uploadDriveFile: (file, parent_folder_id = null) => {
        const form = new FormData();
        form.append('file', file);
        if (parent_folder_id) form.append('parent_folder_id', parent_folder_id);
        return api.post('/social/drive/files/upload', form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }).then((r) => r.data.data);
    },
    renameDriveFile: (fileId, name) =>
        api.patch(`/social/drive/files/${fileId}/rename`, { name }).then((r) => r.data.data),
    moveDriveFile: (fileId, target_folder_id) =>
        api.patch(`/social/drive/files/${fileId}/move`, { target_folder_id }).then((r) => r.data.data),
    deleteDriveFile: (fileId, permanent = false) =>
        api.delete(`/social/drive/files/${fileId}`, { params: permanent ? { permanent: 1 } : {} }).then((r) => r.data.data),
    toggleDriveFavorite: (folder_id, folder_name) =>
        api.post('/social/drive/favorites', { folder_id, folder_name }).then((r) => r.data.data),
    setDriveDefaultFolder: (folder_id, folder_name) =>
        api.post('/social/drive/default-folder', { folder_id, folder_name }).then((r) => r.data.data),
    setDriveFolderLock: (locked, password = null) =>
        api.post('/social/drive/lock-folder', { locked, ...(password ? { password } : {}) }).then((r) => r.data.data),
    disconnectDrive: () => api.delete('/social/drive/disconnect'),
    publishFromDrive: (contentId, privacy_status = 'private') =>
        api.post(`/social/contents/${contentId}/publish-from-drive`, { privacy_status }).then((r) => r.data.data),
    resolvePublish: (contentId, payload) =>
        api.post(`/social/contents/${contentId}/resolve-publish`, payload).then((r) => r.data.data),
    syncContentToYouTube: (contentId, privacy_status = null) =>
        api.post(`/social/contents/${contentId}/sync-youtube`, privacy_status ? { privacy_status } : {}).then((r) => r.data.data),
    syncContentToFacebook: (contentId) =>
        api.post(`/social/contents/${contentId}/sync-facebook`).then((r) => r.data.data),
    syncYouTubeToPlanner: (accountId, limit = 25) =>
        api.post(`/social/accounts/${accountId}/sync-youtube-planner`, { limit }).then((r) => r.data.data),
    syncInstagramToPlanner: (accountId, limit = 500) =>
        api.post(`/social/accounts/${accountId}/sync-instagram-planner`, { limit }).then((r) => r.data.data),
    duplicateContent: (contentId) =>
        api.post(`/social/contents/${contentId}/duplicate`).then((r) => r.data.data),
};
