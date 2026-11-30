let csrf;
const apiBase = new URL('api/', document.baseURI);
export async function api(path, data){
  const send = async (endpoint, body, token) => {
    const res = await fetch(new URL(endpoint, apiBase), {
      method:body === undefined ? 'GET':'POST',
      headers:{Accept:'application/json',...(body === undefined ? {} : {'Content-Type':'application/json','X-CSRF-TOKEN':token})},
      body:body === undefined ? undefined : JSON.stringify(body),
      cache:'no-store'
    });
    const json = await res.json().catch(()=>({message:'The server returned an unexpected response.'}));
    if (!res.ok || !json || typeof json !== 'object') {
      if(res.status===419) csrf=undefined;
      throw new Error(Object.values(json?.errors||{})[0]?.[0] || json?.message || 'Request failed.');
    }
    return json;
  };
  if(data !== undefined && !csrf) csrf=(await send('session')).csrf;
  const result=await send(path,data,csrf);
  if(result.csrf) csrf=result.csrf;
  return result;
}
