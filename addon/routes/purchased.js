import LibraryRoute from './library';

/** Library › Purchased: the registry organization's licences and subscriptions (E8a). */
export default class PurchasedRoute extends LibraryRoute {
    permissions = ['registry-bridge list extension-purchase'];
}
