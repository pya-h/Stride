const status = document.querySelector('#status');
const list = document.querySelector('#users');

async function loadUsers() {
  status.textContent = 'Loading...';
  list.replaceChildren();

  const response = await fetch('/api/users');
  if (!response.ok) {
    throw new Error(`Backend returned ${response.status}`);
  }

  const responseDocument = await response.json();
  for (const user of responseDocument.users ?? []) {
    const item = document.createElement('li');
    item.textContent = `${user.id}: ${user.name}`;
    list.append(item);
  }
  status.textContent = `${responseDocument.users?.length ?? 0} users loaded`;
}

document.querySelector('#load').addEventListener('click', () => {
  loadUsers().catch((error) => {
    status.textContent = error.message;
  });
});
