import LibraryRoute from './library';

/** Library › Updates: the installed extensions, those with a newer release first (E7b). */
export default class UpdatesRoute extends LibraryRoute {
    permissions = ['registry-bridge list extension-install'];
}
