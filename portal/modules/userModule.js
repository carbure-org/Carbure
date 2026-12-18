/**
 * User Module
 * 
 * Manages user administration state and methods.
 * Provides functionality for listing, creating, updating, and deleting users.
 * 
 * @module userModule
 */

/**
 * Creates a user module mixin for Vue components
 * @param {Function} getApiService - Function that returns the API service instance
 * @returns {Object} Vue mixin with user methods and data
 */
export function createUserModule(getApiService) {
    return {
        data() {
            return {
                users: [],
                loadingUsers: false,
                userError: null,
                showUserModal: false,
                userToEdit: null,
                userFormData: {
                    username: '',
                    password: '',
                    email: '',
                    firstname: '',
                    lastname: '',
                    role: 'member'
                }
            };
        },

        methods: {
            /**
             * Loads all users from the API
             * @returns {Promise<void>}
             */
            async loadUsers() {
                const apiService = getApiService();
                if (!apiService) {
                    console.error('API service not initialized');
                    return;
                }

                this.loadingUsers = true;
                this.userError = null;

                try {
                    this.users = await apiService.fetchUsers();
                } catch (error) {
                    console.error('Error loading users:', error);
                    this.userError = this.apiErrorText(error);
                    this.error = this.t('errorLoadingUsers');
                } finally {
                    this.loadingUsers = false;
                }
            },

            /**
             * Role of a user, as the API returns it
             * @param {Object} user - User
             * @returns {string} admin, member or viewer
             */
            userRole(user) {
                return ['admin', 'viewer'].includes(user.role) ? user.role : 'member';
            },

            /**
             * Translation key of a role
             * @param {string} role - admin, member or viewer
             * @returns {string}
             */
            roleLabel(role) {
                return { admin: 'role_admin', viewer: 'role_viewer' }[role] || 'role_user';
            },

            /**
             * Opens the user modal for creating a new user
             */
            openAddUserModal() {
                this.userToEdit = null;
                this.userFormData = {
                    username: '',
                    password: '',
                    email: '',
                    firstname: '',
                    lastname: '',
                    role: 'member'
                };
                this.showUserModal = true;
            },

            /**
             * Opens the user modal for editing an existing user
             * @param {Object} user - User to edit
             */
            openEditUserModal(user) {
                this.userToEdit = user;
                this.userFormData = {
                    username: user.username,
                    password: '', // Password is not loaded for security
                    email: user.email,
                    firstname: user.firstname || '',
                    lastname: user.lastname || '',
                    role: this.userRole(user)
                };
                this.showUserModal = true;
            },

            /**
             * Closes the user modal
             */
            closeUserModal() {
                this.showUserModal = false;
                this.userToEdit = null;
                this.userFormData = {
                    username: '',
                    password: '',
                    email: '',
                    firstname: '',
                    lastname: '',
                    role: 'member'
                };
            },

            /**
             * Validates user form data
             * @returns {boolean} True if valid, false otherwise
             */
            validateUserForm() {
                if (!this.userFormData.username || this.userFormData.username.trim() === '') {
                    this.showToast(this.t('usernameRequired'));
                    return false;
                }

                if (!this.userFormData.email || this.userFormData.email.trim() === '') {
                    this.showToast(this.t('emailRequired'));
                    return false;
                }

                // Email validation
                const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!emailRegex.test(this.userFormData.email)) {
                    this.showToast(this.t('emailInvalid'));
                    return false;
                }

                // Password required only for new users
                if (!this.userToEdit && (!this.userFormData.password || this.userFormData.password.trim() === '')) {
                    this.showToast(this.t('passwordRequired'));
                    return false;
                }

                // Password strength check (minimum 8 characters)
                if (this.userFormData.password && this.userFormData.password.length < 8) {
                    this.showToast(this.t('passwordTooShort'));
                    return false;
                }

                return true;
            },

            /**
             * Submits the user form (create or update)
             * @returns {Promise<void>}
             */
            async submitUserForm() {
                if (!this.validateUserForm()) {
                    return;
                }

                const apiService = getApiService();
                if (!apiService) {
                    console.error('API service not initialized');
                    return;
                }

                try {
                    if (this.userToEdit) {
                        // Update existing user
                        await apiService.updateUser(
                            this.userToEdit.id,
                            this.userFormData.email,
                            this.userFormData.firstname,
                            this.userFormData.lastname,
                            this.userFormData.password,
                            null,
                            null,
                            undefined,
                            this.userFormData.role
                        );
                        this.showToast(this.t('userUpdated'));
                        await this.loadUsers(); // Reload user list
                    } else {
                        // Create new user
                        await apiService.createUser(
                            this.userFormData.username,
                            this.userFormData.password,
                            this.userFormData.email,
                            this.userFormData.firstname,
                            this.userFormData.lastname,
                            this.userFormData.role
                        );
                        this.showToast(this.t('userCreated'));
                        await this.loadUsers(); // Reload user list
                    }
                    this.closeUserModal();
                } catch (error) {
                    console.error('Error submitting user form:', error);
                    this.showToast(this.apiErrorText(error) || (this.t('errorSavingUser')));
                }
            },

            /**
             * Checks if a user is locked after too many failed logins
             * @param {Object} user - User
             * @returns {boolean}
             */
            isLocked(user) {
                return !!user.locked_until && new Date(String(user.locked_until).replace(' ', 'T')) > new Date();
            },

            /**
             * Closes every session of a user, or of the logged-in user ("sign out everywhere"):
             * this browser stays signed in (the API renews its session cookie)
             * @param {Object} [user] - User of the Users tab (administrators); the logged-in user by default
             * @returns {Promise<void>}
             */
            async signOutEverywhere(user = null) {
                const own = !user || Number(user.id) === Number(this.currentUser?.id);
                const params = { username: user?.username };
                const closed = await this.askConfirm({
                    title: this.t(own ? 'signOutEverywhere' : 'signOutUser'),
                    message: this.t(own ? 'signOutEverywhereConfirm' : 'signOutUserConfirm', params),
                    warning: this.t(own ? 'signOutEverywhereWarning' : 'signOutUserWarning'),
                    confirmLabel: this.t(own ? 'signOutEverywhere' : 'signOutUser'),
                    icon: 'logout',
                    danger: true,
                    action: async () => {
                        await getApiService().signOutEverywhere(own ? null : user.id);
                    }
                });
                if (closed) {
                    this.showToast(this.t(own ? 'signOutEverywhereDone' : 'signOutUserDone', params));
                }
            },

            /**
             * Unlocks a user locked after too many failed logins
             * @param {Object} user - User
             * @returns {Promise<void>}
             */
            async unlockUser(user) {
                try {
                    await getApiService().unlockUser(user.id);
                    this.showToast(this.t('userUnlocked', { username: user.username }));
                    await this.loadUsers();
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                }
            },

            /**
             * Deletes a user
             * @param {Object} user - User to delete
             * @returns {Promise<void>}
             */
            async deleteUser(user) {
                if (!confirm(this.t('confirmDeleteUser', { username: user.username }) || 
                    `Êtes-vous sûr de vouloir supprimer l'utilisateur ${user.username} ?`)) {
                    return;
                }

                const apiService = getApiService();
                if (!apiService) {
                    console.error('API service not initialized');
                    return;
                }

                try {
                    await apiService.deleteUser(user.id);
                    this.showToast(this.t('userDeleted'));
                    await this.loadUsers(); // Reload user list
                } catch (error) {
                    console.error('Error deleting user:', error);
                    this.showToast(this.apiErrorText(error) || (this.t('errorDeletingUser')));
                }
            }
        }
    };
}
