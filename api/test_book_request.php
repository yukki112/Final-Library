<?php
// Simple test page for book request API
?>
<!DOCTYPE html>
<html>
<head>
    <title>Test Book Request API</title>
    <style>
        body { font-family: Arial; padding: 20px; }
        .form-group { margin-bottom: 15px; }
        label { display: block; margin-bottom: 5px; font-weight: bold; }
        input[type=text], textarea { width: 300px; padding: 5px; }
        button { padding: 10px 20px; background: #007bff; color: white; border: none; cursor: pointer; }
        pre { background: #f4f4f4; padding: 10px; margin-top: 20px; }
        .success { color: green; }
        .error { color: red; }
    </style>
</head>
<body>
    <h1>Test Book Request API</h1>
    
    <div class="form-group">
        <label>Title:</label>
        <input type="text" id="title" value="Test Book">
    </div>
    
    <div class="form-group">
        <label>Author:</label>
        <input type="text" id="author" value="Test Author">
    </div>
    
    <div class="form-group">
        <label>Reason:</label>
        <textarea id="reason">Test reason for requesting this book</textarea>
    </div>
    
    <div class="form-group">
        <label>Copies:</label>
        <input type="number" id="copies" value="5">
    </div>
    
    <button onclick="testAPI()">Send Test Request</button>
    
    <h3>Response:</h3>
    <pre id="response"></pre>
    
    <script>
    async function testAPI() {
        const responseDiv = document.getElementById('response');
        responseDiv.textContent = 'Sending request...';
        responseDiv.className = '';
        
        const requestData = {
            title: document.getElementById('title').value,
            author: document.getElementById('author').value,
            reason: document.getElementById('reason').value,
            copies: parseInt(document.getElementById('copies').value) || 1,
            url: ''
        };
        
        try {
            const response = await fetch('../api/book_request.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(requestData)
            });
            
            const responseText = await response.text();
            
            let result;
            try {
                result = JSON.parse(responseText);
            } catch (e) {
                result = { error: 'Invalid JSON response', raw: responseText };
            }
            
            responseDiv.textContent = JSON.stringify({
                status: response.status,
                statusText: response.statusText,
                headers: Object.fromEntries(response.headers.entries()),
                body: result
            }, null, 2);
            
            if (response.ok) {
                responseDiv.className = 'success';
            } else {
                responseDiv.className = 'error';
            }
            
        } catch (error) {
            responseDiv.textContent = 'Error: ' + error.message;
            responseDiv.className = 'error';
        }
    }
    </script>
</body>
</html>