import LibraryRoute from './library';

/** Library › Installed. */
export default class InstalledRoute extends LibraryRoute {
    permissions = ['registry-bridge list extension-install'];
}
