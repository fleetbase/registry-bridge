import { ExtensionComponent } from '@fleetbase/ember-core/contracts';

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('menu');

        // Register menu item in header
        menuService.registerHeaderMenuItem('Extensions', 'console.extensions', {
            icon: 'shapes',
            priority: 99,
            id: 'registry-bridge',
            slug: 'registry-bridge',
            description: 'Discover, install and buy extensions from the Fleetbase extension registry.',
            shortcuts: [
                {
                    title: 'Explore',
                    description: 'Browse and discover extensions available in the registry.',
                    icon: 'compass',
                    route: 'console.extensions.explore',
                },
                {
                    title: 'Installed',
                    description: 'View and manage extensions currently installed in your console.',
                    icon: 'puzzle-piece',
                    route: 'console.extensions.installed',
                },
                {
                    title: 'Purchased',
                    description: 'Access extensions you have purchased from the registry.',
                    icon: 'receipt',
                    route: 'console.extensions.purchased',
                },
            ],
        });

        // System admin (SH1): the registry connection is the Extensions hub's second tab. Review and publishing
        // moved to the publisher website (registry staff console).
        universe
            .getService('registry')
            .registerRenderableComponent('console:admin:extensions:registry', new ExtensionComponent('@fleetbase/registry-bridge-engine', 'registry-admin-config'));
    },
};
