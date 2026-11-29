/** Leave for another page. A function of its own so tests can observe navigation. */
export function navigate(url: string): void {
  window.location.assign(url);
}
