require('dotenv').config();
const axios = require('axios');

const ICLOUD_SUBDOMAIN = process.env.ICLOUD_SUBDOMAIN || 'p188-maildomainws.icloud.com';
const DSID = process.env.DSID;
const CLIENT_ID = process.env.CLIENT_ID;
const COOKIES = process.env.ICLOUD_COOKIES;

const getICloudHeaders = () => ({
    'accept': '*/*',
    'accept-language': 'en-US,en;q=0.9',
    'content-type': 'text/plain',
    'cookie': COOKIES,
    'origin': 'https://www.icloud.com',
    'referer': 'https://www.icloud.com/',
    'sec-ch-ua': '"Chromium";v="148", "Google Chrome";v="148", "Not/A)Brand";v="99"',
    'sec-ch-ua-mobile': '?0',
    'sec-ch-ua-platform': '"Windows"',
    'sec-fetch-dest': 'empty',
    'sec-fetch-mode': 'cors',
    'sec-fetch-site': 'same-site',
    'user-agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36'
});

async function run() {
    try {
        console.log("1. Generating...");
        const genUrl = `https://${ICLOUD_SUBDOMAIN}/v1/hme/generate?clientBuildNumber=2616Build17&clientMasteringNumber=2616Build17&clientId=${CLIENT_ID}&dsid=${DSID}`;
        const genRes = await axios.post(genUrl, { langCode: "en-us" }, { headers: getICloudHeaders() });
        console.log("Generate Response:", JSON.stringify(genRes.data, null, 2));
        
        const hme = genRes.data.result.hme;
        
        console.log("\n2. Reserving...");
        const resUrl = `https://${ICLOUD_SUBDOMAIN}/v1/hme/reserve?clientBuildNumber=2616Build17&clientMasteringNumber=2616Build17&clientId=${CLIENT_ID}&dsid=${DSID}`;
        const reserveRes = await axios.post(resUrl, { hme, label: "testlabel", note: "" }, { headers: getICloudHeaders() });
        console.log("Reserve Response:", JSON.stringify(reserveRes.data, null, 2));
        
        const hmeData = reserveRes.data.result.hme;
        const anonymousId = hmeData.anonymousId; // I guess it returns this? Or maybe it's in a different field?
        
        console.log("\n3. Getting...");
        const getUrl = `https://${ICLOUD_SUBDOMAIN}/v2/hme/get?clientBuildNumber=2616Build17&clientMasteringNumber=2616Build17&clientId=${CLIENT_ID}&dsid=${DSID}`;
        const getRes = await axios.post(getUrl, { anonymousId }, { headers: getICloudHeaders() });
        console.log("Get Response:", JSON.stringify(getRes.data, null, 2));
        
    } catch (e) {
        console.error("Error:", e.response ? JSON.stringify(e.response.data, null, 2) : e.message);
    }
}

run();
