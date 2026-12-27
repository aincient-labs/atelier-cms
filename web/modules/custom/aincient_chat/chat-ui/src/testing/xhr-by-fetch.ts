/** Files leave through XMLHttpRequest, which jsdom would really send. In every
 *  test it asks the test's `fetch` instead, so that one stub answers everything. */
(globalThis as Record<string, unknown>).XMLHttpRequest = class {
  upload = {};
  status = 0;
  responseText = "";
  onload = (): void => {};
  onerror = (): void => {};
  onabort = (): void => {};
  private to: [string, string] = ["", ""];
  private headers: Record<string, string> = {};
  open(method: string, url: string): void {
    this.to = [method, url];
  }
  setRequestHeader(name: string, value: string): void {
    this.headers[name] = value;
  }
  getResponseHeader(): null {
    return null;
  }
  abort(): void {
    this.onabort();
  }
  send(body: FormData): void {
    void fetch(this.to[1], { method: this.to[0], headers: this.headers, body }).then(
      async (res) => {
        this.status = res.status;
        this.responseText = await res.text();
        this.onload();
      },
      () => this.onerror(),
    );
  }
};
