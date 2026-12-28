import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', named(() => import('./Page')), {
            // Only where Java or the Bedrock server starts something. Other games do not see the entry.
            // And only where Plans leaves it open. The hook first: it is not to be skipped.
            visible: function useHere({ server }) {
                const open = useOpen('worlds', server);
                return open && /(^|[\s/])java\s|bedrock_server/.test(server?.attributes.invocation ?? '');
            },
        });
    },
});
