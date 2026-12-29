import { createApiClient, createFetchTransport } from './generated/api.js';

const status = document.querySelector<HTMLParagraphElement>('#status');
const list = document.querySelector<HTMLUListElement>('#users');
const loadButton = document.querySelector<HTMLButtonElement>('#load');

if (!status || !list || !loadButton) {
  throw new Error('Browser example markup is incomplete');
}

const api = createApiClient({
  baseUrl: '',
  transport: createFetchTransport(),
});

async function loadUsers(): Promise<void> {
  status!.textContent = 'Loading...';
  list!.replaceChildren();

  const payload = await api.listUsers();
  for (const user of payload.users ?? []) {
    const item = document.createElement('li');
    item.textContent = `${user.id}: ${user.name}`;
    list!.append(item);
  }
  status!.textContent = `${payload.users?.length ?? 0} users loaded`;
}

loadButton.addEventListener('click', () => {
  loadUsers().catch((error: unknown) => {
    status!.textContent = error instanceof Error ? error.message : String(error);
  });
});
